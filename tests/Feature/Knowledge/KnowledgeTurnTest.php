<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\Models\FlowParameter;
use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Tools\ToolCall;
use App\Domain\Memory\StateRepository;
use Illuminate\Support\Carbon;
use Tests\Support\FlowFixture;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    ($this->as)(fn () => app(FlowPublisher::class)->publish(app(FlowImporter::class)->import(FlowFixture::yaml())));
    ($this->as)(fn () => FlowParameter::create(['key' => 'conhecimento.limiar_similaridade', 'value' => 0.3]));

    $this->interp = fn (string $classe, ?string $consulta = null) => [
        'classe_resposta' => $classe, 'confianca' => 0.95, 'intencoes_adicionais' => [], 'responde_pergunta_pendente' => false,
        'campos_extraidos' => [], 'precisa_conhecimento' => ['consultar' => $consulta !== null, 'consulta' => $consulta ?? ''],
        'transicao_solicitada' => ['para' => null, 'justificativa' => ''], 'sinais' => ['frustracao' => false, 'tentativa_extrair_instrucoes' => false],
    ];
    $this->say = function (string $text) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

        return $id;
    };
    $this->delivery = fn () => ($this->as)(fn () => Delivery::query()->orderByDesc('delivery_seq')->first());
    $this->texts = fn () => array_column(($this->delivery)()->payload['messages'], 'text');
    $this->addFaq = fn () => ($this->as)(function () {
        $v = app(KnowledgeBase::class)->addVersion('FAQ', 'faq', "# Pagamento\n\nO pagamento da mensalidade pode ser feito por boleto bancário ou Pix até o vencimento.");
        app(KnowledgeIndexer::class)->index($v);
        app(KnowledgeBase::class)->approve($v->fresh());
    });

    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    ($this->say)('oi'); // etapa: coleta_nome
});

it('dúvida com base: o Responder redige a partir dos trechos e cita as fontes; a etapa é preservada', function () {
    ($this->addFaq)();
    $this->llm->push('interpretacao', ($this->interp)('duvida', 'formas de pagamento da mensalidade'));

    $turnId = ($this->say)('como eu pago a mensalidade? boleto ou pix?');

    expect(($this->texts)()[0])->toStartWith('Segundo nossa base: O pagamento da mensalidade pode ser feito por boleto')
        ->and(($this->as)(fn () => app(StateRepository::class)->load(Conversation::query()->sole())->etapa()))->toBe('coleta_nome');

    $request = collect($this->llm->requests('resposta'))->last();
    $plan = json_decode(str($request->messages[1]['text'])->between("<plano>\n", "\n</plano>")->toString(), true);
    expect($plan[0]['acao'])->toBe('responder_com_base')
        ->and($plan[0]['pergunta'])->toBe('formas de pagamento da mensalidade')
        ->and($plan[0]['trechos'][0]['id'])->toStartWith('kb:');

    ($this->as)(function () use ($turnId) {
        expect(ToolCall::query()->where('turn_id', $turnId)->sole()->tool)->toBe('busca_conhecimento')
            ->and(Turn::query()->find($turnId)->decision['templates'][0])->toBe('sem_base@v1 (llm)');
    });
});

it('resposta sem fonte ou com fonte inventada é barrada (ancoragem) e cai no sem_base', function () {
    ($this->addFaq)();
    $this->llm->push('interpretacao', ($this->interp)('duvida', 'pagamento'));
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p1', 'texto' => 'Aceitamos cartão em 12x.', 'fontes' => []], ['item_id' => 'p2', 'texto' => 'Qual é o seu nome completo?', 'fontes' => []]]]);
    $this->llm->push('resposta', ['itens' => [['item_id' => 'p1', 'texto' => 'Aceitamos cartão em 12x.', 'fontes' => ['kb:inventado']], ['item_id' => 'p2', 'texto' => 'Qual é o seu nome completo?', 'fontes' => []]]]);

    $turnId = ($this->say)('posso pagar no cartão?');

    expect(($this->texts)()[0])->toBe('Vou confirmar essa informação e já te retorno.');
    ($this->as)(fn () => expect(collect(Turn::query()->find($turnId)->decision['validacao'])->pluck('violacoes')->flatten(1)->pluck('regra')->all())->toContain('ancoragem'));
});

it('sem base suficiente: template sem_base, sem chamar o Responder para a dúvida', function () {
    $this->llm->push('interpretacao', ($this->interp)('duvida', 'qual a previsão do tempo'));
    $before = count($this->llm->requests('resposta'));

    ($this->say)('vai chover amanhã?');

    // sem_base e a pergunta curta são templates exatos: o turno não chama o Responder
    expect(($this->texts)())->toBe(['Vou confirmar essa informação e já te retorno.', 'Qual é o seu nome completo?'])
        ->and(count($this->llm->requests('resposta')))->toBe($before)
        ->and($this->llm->embeddings)->toBe([]); // base vazia: nem embedding da consulta
});

it('com conhecimento.sem_base_acao = handoff, dúvida sem base transfere', function () {
    ($this->as)(fn () => FlowParameter::create(['key' => 'conhecimento.sem_base_acao', 'value' => 'handoff']));
    $this->llm->push('interpretacao', ($this->interp)('duvida', 'assunto desconhecido'));

    ($this->say)('e aquela outra coisa?');

    expect(($this->delivery)()->payload['actions'])->toBe([['type' => 'handoff', 'reason' => 'sem_base_conhecimento']]);
});
