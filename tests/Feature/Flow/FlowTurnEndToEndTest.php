<?php

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnFailed;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\FlowTurnHandler;
use App\Domain\Flow\Interpretation\Interpreter;
use App\Domain\Flow\Interpretation\InterpretRequest;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Memory\StateRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlowFixture as F;
use Tests\Support\ScriptedInterpreter;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->interpreter = new ScriptedInterpreter;
    $this->app->instance(Interpreter::class, $this->interpreter);
    $this->app->bind(TurnHandler::class, FlowTurnHandler::class);
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));

    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->version = ($this->as)(fn () => app(FlowPublisher::class)->publish(app(FlowImporter::class)->import(F::yaml())));

    /** Envia uma mensagem e executa o turno depois do debounce. */
    $this->say = function (string $text) {
        $message = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->assertStatus(202)->json();
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));

        return $message;
    };
    $this->lastDelivery = fn () => ($this->as)(fn () => Delivery::query()->orderByDesc('delivery_seq')->first());
    $this->texts = fn () => array_column(($this->lastDelivery)()->payload['messages'], 'text');
    $this->state = fn () => ($this->as)(fn () => app(StateRepository::class)->load(Conversation::query()->sole()));
});

it('conduz a conversa pelo fluxo, com estado, auditoria e entrega por turno', function () {
    $this->interpreter->push(F::interp('neutra'));
    ($this->say)('oi');

    expect(($this->texts)())->toBe(['Olá! Eu sou a Ane, assistente virtual.', 'Para começar, qual é o seu nome completo?'])
        ->and(($this->lastDelivery)()->payload['state'])->toBe(['etapa' => 'coleta_nome', 'status' => 'aguardando_cliente'])
        ->and(($this->lastDelivery)()->payload['flow_version'])->toBe('fixture_neutro@1');

    ($this->as)(function () {
        $conversation = Conversation::query()->sole();
        expect($conversation->flow_version_id)->toBe($this->version->id)
            ->and($conversation->status)->toBe(ConversationStatus::AguardandoCliente);
    });
    expect(($this->state)()->core['ultima_pergunta'])->toBe('Para começar, qual é o seu nome completo?')
        ->and(($this->state)()->version)->toBe(1);

    // o interpretador recebe o estado e o fluxo
    $this->interpreter->push(function (InterpretRequest $request) {
        expect($request->state->etapa())->toBe('coleta_nome')
            ->and($request->turn->messages->first()->content)->toBe('meu nome é joão da silva');

        return F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [[...F::field('nome_cliente', 'joão da silva'), 'seq_origem' => 2]]]);
    });
    $second = ($this->say)('meu nome é joão da silva');

    expect(($this->texts)())->toBe(['Obrigada, João! Agora envie uma foto do seu documento de identificação.']);
    $state = ($this->state)();
    expect($state->etapa())->toBe('envio_documento')
        ->and($state->field('nome_cliente')->mensagemOrigem)->toBe($second['id'])
        ->and($state->version)->toBe(2);

    // pergunta no meio da etapa: responde sem inventar e repete a pergunta curta
    $this->interpreter->push(F::interp('duvida'));
    ($this->say)('isso é seguro?');
    expect(($this->texts)())->toBe(['Vou confirmar essa informação e já te retorno.', 'Obrigada, João! Agora envie uma foto do seu documento de identificação.'])
        ->and(($this->state)()->etapa())->toBe('envio_documento');

    ($this->as)(function () {
        expect(StateEvent::query()->where('path', 'dados.nome_cliente')->sole()->after['valor'])->toBe('joão da silva')
            ->and(StateEvent::query()->where('path', 'core.etapa')->pluck('after')->all())->toBe(['saudacao', 'coleta_nome', 'envio_documento']);

        $turn = Turn::query()->orderByDesc('created_at')->first();
        expect($turn->interpretation['classe_resposta'])->toBe('duvida')
            ->and($turn->parameters_snapshot['interpretacao.confianca_minima'])->toBe(0.7)
            ->and($turn->decision['templates'])->toBe(['sem_base@v1', 'pedir_documento@v1'])
            ->and($turn->flow_version_id)->toBe($this->version->id);

        // estado e dados pessoais criptografados no banco
        expect(DB::table('conversation_state')->value('dados'))->not->toContain('joão');
    });
});

it('handoff decidido pelo fluxo silencia o bot e sai como ação no callback', function () {
    $this->interpreter->push(F::interp('pedido_humano'));
    ($this->say)('quero falar com uma pessoa');

    $delivery = ($this->lastDelivery)();
    expect($delivery->payload['actions'])->toBe([['type' => 'handoff', 'reason' => 'pedido_do_cliente']])
        ->and($delivery->payload['messages'][0]['text'])->toBe('Vou te transferir para um atendente.')
        ->and($delivery->payload['state']['status'])->toBe('humano');
    ($this->as)(fn () => expect(Conversation::query()->sole()->status)->toBe(ConversationStatus::Humano));
});

it('se o estado mudar durante o turno (ex.: painel), o turno é refeito com o estado novo', function () {
    $this->interpreter->push(F::interp('neutra'));
    ($this->say)('oi');

    $this->interpreter->push(function () {
        // edição concorrente do estado
        ConversationStateRecord::query()->update(['version' => DB::raw('version + 1')]);

        return F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]);
    });
    $this->interpreter->push(F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]));

    $message = $this->postMessage($this->key, $this->messagePayload(['text' => 'Ana']))->json();
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));

    ($this->as)(fn () => expect(Turn::query()->find($message['turn_id'])->status)->toBe(TurnStatus::Collecting));
    expect(($this->lastDelivery)()->delivery_seq)->toBe(1);

    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    expect(($this->texts)())->toBe(['Obrigada, Ana! Agora envie uma foto do seu documento de identificação.'])
        ->and(($this->state)()->etapa())->toBe('envio_documento');
});

it('sem fluxo publicado o turno falha sem avançar e, após as tentativas, transfere', function () {
    ($this->as)(fn () => DB::table('flow_definitions')->update(['published_version_id' => null]));

    $message = ($this->say)('oi');
    foreach ([11, 31] as $wait) {
        $this->travel($wait)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    }

    $delivery = ($this->lastDelivery)();
    expect($delivery->payload['actions'])->toBe([['type' => 'handoff', 'reason' => 'sem_fluxo_publicado']])
        ->and($this->interpreter->requests)->toBe([]);
    ($this->as)(fn () => expect(ConversationStateRecord::query()->count())->toBe(0));
});

it('falha do interpretador (modelo) não avança o fluxo nem grava estado', function () {
    $this->interpreter->push(new TurnFailed('timeout', 'falha_modelo'))->push(F::interp('neutra'));

    $message = ($this->say)('oi');
    ($this->as)(fn () => expect(ConversationStateRecord::query()->count())->toBe(0));

    $this->travel(11)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    expect(($this->state)()->etapa())->toBe('coleta_nome');
});

it('o estado sobrevive entre turnos e o estado da conversa aparece na API', function () {
    $this->interpreter->push(F::interp('dado_fornecido', 0.95, ['campos_extraidos' => [F::field('nome_cliente', 'Ana')]]));
    ($this->say)('oi, sou a Ana');

    $this->withToken($this->key)->getJson('/api/v1/conversations/conta1:+5584999990000')
        ->assertJsonPath('etapa', 'envio_documento')
        ->assertJsonPath('flow_version', 'fixture_neutro@1')
        ->assertJsonPath('aguardando_resposta', true)
        ->assertJsonPath('dados.nome_cliente.fonte', 'confirmado')
        ->assertJsonPath('dados.nome_cliente.valor', '***');
});
