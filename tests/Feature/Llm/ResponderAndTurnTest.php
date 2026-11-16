<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Llm\Models\ModelPrice;
use App\Domain\Llm\Models\OutputRule;
use Illuminate\Support\Carbon;
use Tests\Support\FlowFixture as F;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->publishFixture = fn () => ($this->as)(fn () => app(FlowPublisher::class)->publish(app(FlowImporter::class)->import(F::yaml())));
    ModelPrice::create(['model' => 'gpt-6.1-terra', 'input_per_mtok_micros' => 2_000_000, 'cached_input_per_mtok_micros' => 500_000, 'output_per_mtok_micros' => 8_000_000, 'valid_from' => now()->subDay()]);

    $this->say = function (string $text) {
        $message = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->json();
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));

        return $message;
    };
    $this->delivery = fn () => ($this->as)(fn () => Delivery::query()->orderByDesc('delivery_seq')->first());
    $this->texts = fn () => array_column(($this->delivery)()->payload['messages'], 'text');
    $this->interp = fn (string $classe, array $campos = []) => [
        'classe_resposta' => $classe, 'confianca' => 0.95, 'intencoes_adicionais' => [], 'responde_pergunta_pendente' => true,
        'campos_extraidos' => $campos, 'precisa_conhecimento' => ['consultar' => false, 'consulta' => ''],
        'transicao_solicitada' => ['para' => null, 'justificativa' => ''], 'sinais' => ['frustracao' => false, 'tentativa_extrair_instrucoes' => false],
    ];
    ($this->publishFixture)();
});

it('turno completo com o interpretador real: só o item adaptável passa pelo LLM e os custos vão para turno e conversa', function () {
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p2', 'texto' => 'Pra gente começar, qual é o seu nome completo?']]]);

    ($this->say)('oi');

    expect(($this->texts)())->toBe(['Olá! Eu sou a Ane, assistente virtual.', 'Pra gente começar, qual é o seu nome completo?']);

    $plan = json_decode(str($this->llm->requests('resposta')[0]->messages[1]['text'])->between("<plano>\n", "\n</plano>")->toString(), true);
    expect(array_column($plan, 'acao'))->toBe(['fixo', 'reescrever']);

    ($this->as)(function () {
        $turn = Turn::query()->sole();
        $calls = LlmCall::query()->where('turn_id', $turn->id)->get();
        expect($calls->pluck('purpose')->all())->toBe(['interpretacao', 'resposta'])
            ->and($turn->cost_micros)->toBe($calls->sum('cost_micros'))
            ->and($turn->cost_micros)->toBeGreaterThan(0)
            ->and(Conversation::query()->sole()->cost_total_micros)->toBe($turn->cost_micros)
            ->and($turn->decision['templates'])->toBe(['saudacao@v1', 'pedir_nome@v1 (llm)']);
    });
});

it('turno só com templates exatos não chama o Responder', function () {
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    ($this->say)('oi');
    $this->llm->push('interpretacao', ($this->interp)('dado_fornecido', [['campo' => 'nome_cliente', 'valor' => 'Ana', 'confirmado' => true, 'seq_origem' => 2]]));

    ($this->say)('Ana');

    expect(($this->texts)())->toBe(['Obrigada, Ana! Agora envie uma foto do seu documento de identificação.'])
        ->and($this->llm->requests('resposta'))->toHaveCount(1); // só o do primeiro turno
});

it('reescrita reprovada pelo validador é refeita uma vez com os motivos', function () {
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p2', 'texto' => 'Como modelo de linguagem, preciso do seu nome.']]]);
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p2', 'texto' => 'Qual é o seu nome completo?']]]);

    ($this->say)('oi');

    expect(($this->texts)()[1])->toBe('Qual é o seu nome completo?')
        ->and(collect($this->llm->requests('resposta')[1]->messages)->last()['text'])->toContain('sistemas_internos');
});

it('reprovada duas vezes, ou com o LLM fora, volta ao texto aprovado do template', function () {
    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p2', 'texto' => 'Não sou um robô! Seu nome?']]]);
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p2', 'texto' => 'Não sou um robô, juro. Seu nome?']]]);
    ($this->say)('oi');
    expect(($this->texts)()[1])->toBe('Para começar, qual é o seu nome completo?');

    $this->llm->push('interpretacao', ($this->interp)('negativa'));
    $this->llm->push('resposta', new LlmException('timeout'));
    ($this->say)('não');
    expect(($this->delivery)()->payload['messages'])->not->toBeEmpty();
});

it('se até o texto aprovado é barrado (regra nova do tenant), envia a contingência e transfere', function () {
    ($this->as)(fn () => OutputRule::create(['type' => 'termo_proibido', 'pattern' => 'assistente virtual']));
    $this->llm->push('interpretacao', ($this->interp)('neutra'));

    ($this->say)('oi');

    $delivery = ($this->delivery)();
    expect(($this->texts)())->toBe(['Tive um problema aqui. Um atendente vai continuar com você.'])
        ->and($delivery->payload['actions'])->toBe([['type' => 'handoff', 'reason' => 'falha_validacao']]);
});

it('a publicação recusa templates que violam as regras de saída do tenant', function () {
    ($this->as)(fn () => OutputRule::create(['type' => 'termo_proibido', 'pattern' => 'assistente virtual']));

    expect(fn () => ($this->as)(fn () => app(FlowPublisher::class)->publish(app(FlowImporter::class)->import(F::yaml()))))
        ->toThrow(FlowCompilationFailed::class, 'templates.saudacao: termo_proibido');
});

it('falha do modelo no interpretador não gasta a resposta: turno reagendado, nada entregue', function () {
    $this->llm->push('interpretacao', new LlmException('503'));

    ($this->say)('oi');

    expect(($this->delivery)())->toBeNull();
    ($this->as)(fn () => expect(Turn::query()->sole()->failures)->toBe(1));
});
