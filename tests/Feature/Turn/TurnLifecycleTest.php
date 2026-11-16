<?php

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\HandoffService;
use App\Domain\Conversation\MessageIngestor;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\HumanHandoff;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\OutboundMessage;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnFailed;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Conversation\Turn\TurnResult;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Support\ConversationLock;
use App\Domain\Tenancy\Models\ApiClient;
use App\Jobs\DeliverJob;
use App\Jobs\ProcessTurnJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedTurnHandler;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant, 'client' => $this->client] = $this->makeClient();
    $this->handler = new ScriptedTurnHandler;
    $this->app->instance(TurnHandler::class, $this->handler);
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));

    $this->runTurn = fn (string $turnId, ?Carbon $scheduledFor = null) => $this->asTenant(
        $this->tenant, fn () => app(TurnOrchestrator::class)->run($turnId, $scheduledFor)
    );
    $this->turns = fn () => $this->asTenant($this->tenant, fn () => Turn::query()->orderBy('created_at')->get());
    $this->deliveries = fn () => $this->asTenant($this->tenant, fn () => Delivery::query()->orderBy('delivery_seq')->get());
    $this->send = fn (string $id, array $extra = []) => $this->postMessage($this->key, $this->messagePayload(['message_id' => $id, ...$extra]))->json();
});

function reply(string ...$texts): TurnResult
{
    return new TurnResult(messages: array_map(fn ($t) => new OutboundMessage($t, 800), $texts), etapa: 'saudacao');
}

it('agrupa mensagens seguidas num único turno e estende o prazo até a espera máxima', function () {
    ($this->send)('m1');
    $this->travel(3)->seconds();
    ($this->send)('m2');
    $this->travel(3)->seconds();
    ($this->send)('m3');

    $turn = ($this->turns)()->sole();
    expect($turn->input_from_seq)->toBe(1)->and($turn->input_to_seq)->toBe(3)
        ->and($turn->debounce_deadline->equalTo(now()->addSeconds(4)))->toBeTrue();

    // cliente continua digitando: o prazo para em primeira mensagem + 15 s
    foreach (range(4, 8) as $i) {
        $this->travel(3)->seconds();
        ($this->send)("m$i");
    }
    $turn = ($this->turns)()->sole();
    expect($turn->debounce_deadline->equalTo(Carbon::parse('2026-11-16 13:00:15')))->toBeTrue();
});

it('não executa antes do prazo: devolve a espera, e ignora job obsoleto quando o prazo foi estendido', function () {
    $first = ($this->send)('m1');
    $firstDeadline = now()->addSeconds(4);
    $this->travel(2)->seconds();
    ($this->send)('m2');

    // job do primeiro prazo chega no horário dele: o prazo mudou, outro job cuida
    $this->travelTo($firstDeadline);
    expect(($this->runTurn)($first['turn_id'], $firstDeadline))->toBeNull();

    // job do prazo atual chegando cedo (arredondamento da fila): espera o restante
    $current = ($this->turns)()->sole()->debounce_deadline;
    $this->travelTo($current->copy()->subMilliseconds(1500));
    expect(($this->runTurn)($first['turn_id'], $current))->toBe(2);
    expect($this->handler->calls)->toBeEmpty();

    $this->travelTo($current);
    expect(($this->runTurn)($first['turn_id'], $current))->toBeNull();
    expect($this->handler->calls)->toHaveCount(1)
        ->and($this->handler->calls[0]->messages->pluck('external_message_id')->all())->toBe(['m1', 'm2']);
});

it('confirma resposta, histórico e outbox na mesma transação e entrega com in_reply_to', function () {
    $this->handler->push(reply('Oi! Tudo bem?', 'Como posso ajudar?'));
    $m1 = ($this->send)('m1');
    ($this->send)('m2');
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);

    $turn = ($this->turns)()->sole();
    expect($turn->status)->toBe(TurnStatus::Committed)->and($turn->attempts)->toBe(1);

    $this->asTenant($this->tenant, function () use ($turn) {
        expect(Message::query()->where('direction', 'in')->pluck('status')->unique()->all())->toBe([MessageStatus::Answered]);
        $out = Message::query()->where('direction', 'out')->orderBy('part')->get();
        expect($out->pluck('content')->all())->toBe(['Oi! Tudo bem?', 'Como posso ajudar?'])
            ->and($out->pluck('turn_id')->unique()->all())->toBe([$turn->id]);
    });

    $delivery = ($this->deliveries)()->sole();
    expect($delivery->status)->toBe(DeliveryStatus::Pending)
        ->and($delivery->payload)->toMatchArray([
            'event' => 'response.ready',
            'delivery_id' => $delivery->id,
            'delivery_seq' => 1,
            'conversation_key' => 'conta1:+5584999990000',
            'in_reply_to' => ['m1', 'm2'],
            'messages' => [
                ['seq' => 1, 'type' => 'text', 'text' => 'Oi! Tudo bem?', 'delay_ms' => 800],
                ['seq' => 2, 'type' => 'text', 'text' => 'Como posso ajudar?', 'delay_ms' => 800],
            ],
            'actions' => [],
            'state' => ['etapa' => 'saudacao', 'status' => 'em_andamento'],
            'shadow' => false,
        ]);
    Queue::assertPushedOn('deliveries', DeliverJob::class, fn (DeliverJob $j) => $j->deliveryId === $delivery->id);

    // a resposta aparece no GET da mensagem
    $this->withToken($this->key)->getJson('/api/v1/messages/'.$m1['id'])
        ->assertJsonPath('status', 'answered')
        ->assertJsonPath('response.delivery_id', $delivery->id);
});

it('marca o turno como superseded quando chega mensagem durante o processamento e reprocessa tudo junto', function () {
    $this->handler->push(function (TurnContext $ctx) {
        // mensagem nova chega enquanto o "modelo" pensa
        app(MessageIngestor::class)->ingest(ApiClient::query()->sole(), $this->messagePayload(['message_id' => 'm2', 'text' => 'ah, e outra coisa']));

        return reply('resposta que NÃO pode ser entregue');
    });
    $this->handler->push(reply('resposta considerando m1 e m2'));

    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();
    ($this->runTurn)($m1['turn_id']);

    [$old, $open] = ($this->turns)()->all();
    expect($old->status)->toBe(TurnStatus::Superseded)
        ->and($old->superseded_by)->toBe($open->id)
        ->and($open->status)->toBe(TurnStatus::Collecting)
        ->and($open->input_from_seq)->toBe(1)->and($open->input_to_seq)->toBe(2)
        ->and($open->supersede_count)->toBe(1)
        ->and(($this->deliveries)())->toBeEmpty();
    $this->asTenant($this->tenant, fn () => expect(Message::query()->where('direction', 'out')->count())->toBe(0));

    $this->travel(5)->seconds();
    ($this->runTurn)($open->id);

    expect($this->handler->calls[1]->messages->pluck('external_message_id')->all())->toBe(['m1', 'm2']);
    $delivery = ($this->deliveries)()->sole();
    expect($delivery->payload['in_reply_to'])->toBe(['m1', 'm2'])
        ->and($delivery->payload['messages'][0]['text'])->toBe('resposta considerando m1 e m2');
});

it('depois de max_supersede confirma mesmo com mensagem nova, que fica para o próximo turno', function () {
    config(['ane.turn.max_supersede' => 0]);
    $this->handler->push(function () {
        app(MessageIngestor::class)->ingest(ApiClient::query()->sole(), $this->messagePayload(['message_id' => 'm2']));

        return reply('ok');
    });

    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();
    ($this->runTurn)($m1['turn_id']);

    [$first, $next] = ($this->turns)()->all();
    expect($first->status)->toBe(TurnStatus::Committed)
        ->and($next->status)->toBe(TurnStatus::Collecting)
        ->and($next->input_from_seq)->toBe(2)
        ->and(($this->deliveries)()->sole()->payload['in_reply_to'])->toBe(['m1']);
});

it('em falha do modelo não avança: reagenda com backoff e, após o limite, gera handoff', function () {
    $this->handler->push(new TurnFailed('timeout', 'falha_modelo'))
        ->push(new TurnFailed('timeout', 'falha_modelo'))
        ->push(new TurnFailed('timeout', 'falha_modelo'));

    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);
    $turn = ($this->turns)()->sole();
    expect($turn->status)->toBe(TurnStatus::Collecting)
        ->and($turn->failures)->toBe(1)
        ->and($turn->readyAt()->equalTo(now()->addSeconds(10)))->toBeTrue()
        ->and(($this->deliveries)())->toBeEmpty();

    // antes do backoff, nada acontece
    expect(($this->runTurn)($turn->id))->toBeGreaterThan(0);
    expect($this->handler->calls)->toHaveCount(1);

    $this->travel(11)->seconds();
    ($this->runTurn)($turn->id);
    $this->travel(31)->seconds();
    ($this->runTurn)($turn->id);

    $turn = ($this->turns)()->sole();
    expect($turn->status)->toBe(TurnStatus::Committed)->and($turn->failures)->toBe(3);
    $delivery = ($this->deliveries)()->sole();
    expect($delivery->payload['actions'])->toBe([['type' => 'handoff', 'reason' => 'falha_modelo']])
        ->and($delivery->payload['state']['status'])->toBe('humano');
    $this->asTenant($this->tenant, function () {
        expect(Conversation::query()->sole()->status)->toBe(ConversationStatus::Humano)
            ->and(HumanHandoff::query()->sole()->source)->toBe('motor');
    });
});

it('trata exceção inesperada do handler como falha recuperável', function () {
    $this->handler->push(new RuntimeException('bug'))->push(reply('recuperado'));
    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);
    $this->travel(11)->seconds();
    ($this->runTurn)($m1['turn_id']);

    expect(($this->deliveries)()->sole()->payload['messages'][0]['text'])->toBe('recuperado');
});

it('é idempotente: rodar de novo um turno confirmado não reprocessa nem duplica entrega', function () {
    $this->handler->push(reply('uma vez'));
    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);
    ($this->runTurn)($m1['turn_id']);

    expect($this->handler->calls)->toHaveCount(1)->and(($this->deliveries)())->toHaveCount(1);
});

it('descarta a resposta se a conversa foi para humano durante o turno', function () {
    $this->handler->push(function (TurnContext $ctx) {
        app(HandoffService::class)->handoff($ctx->conversation, 'atendente_assumiu', 'ana', 'api');

        return reply('não deve sair');
    });
    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);

    expect(($this->turns)()->sole()->status)->toBe(TurnStatus::Discarded)
        ->and(($this->deliveries)())->toBeEmpty();
    $this->asTenant($this->tenant, fn () => expect(Message::query()->find($m1['id'])->status)->toBe(MessageStatus::NoReply));
});

it('modo sombra processa e grava a resposta, mas nunca entrega', function () {
    $this->handler->push(reply('resposta sombra'));
    $m1 = ($this->send)('m1', ['shadow' => true]);
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);

    $delivery = ($this->deliveries)()->sole();
    expect($delivery->status)->toBe(DeliveryStatus::ShadowSuppressed)
        ->and($delivery->payload['shadow'])->toBeTrue();
    Queue::assertNotPushed(DeliverJob::class);
});

it('sem resposta (handler da Fase 1) marca as mensagens como no_reply e não cria entrega', function () {
    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();

    ($this->runTurn)($m1['turn_id']);

    expect(($this->turns)()->sole()->status)->toBe(TurnStatus::Committed)->and(($this->deliveries)())->toBeEmpty();
    $this->asTenant($this->tenant, fn () => expect(Message::query()->find($m1['id'])->status)->toBe(MessageStatus::NoReply));
});

it('com o Redis fora, o lock cai para o PostgreSQL e o turno é confirmado', function () {
    $this->handler->push(reply('funcionou sem Redis'));
    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();

    config(['database.redis.cache.port' => 1, 'database.redis.default.port' => 1]);
    app('redis')->purge('cache');
    app('redis')->purge('default');
    app('cache')->forgetDriver('redis');

    ($this->runTurn)($m1['turn_id']);

    expect(($this->turns)()->sole()->status)->toBe(TurnStatus::Committed)
        ->and(($this->deliveries)()->sole()->payload['messages'][0]['text'])->toBe('funcionou sem Redis');
});

it('respeita o lock: outra execução da mesma conversa espera e tenta de novo', function () {
    $m1 = ($this->send)('m1');
    $this->travel(5)->seconds();
    $conversationId = ($this->turns)()->sole()->conversation_id;

    $held = app(ConversationLock::class)->acquire('conv:'.$conversationId, 'outro-worker', 60);

    expect(($this->runTurn)($m1['turn_id']))->toBe(1)->and($this->handler->calls)->toBeEmpty();

    $held->release();
    expect(($this->runTurn)($m1['turn_id']))->toBeNull()->and($this->handler->calls)->toHaveCount(1);
});

it('o job de turno libera de volta para a fila quando ainda não está pronto', function () {
    $m1 = ($this->send)('m1');
    Queue::assertPushed(ProcessTurnJob::class, function (ProcessTurnJob $job) use ($m1) {
        return $job->turnId === $m1['turn_id'] && $job->tenantId === $this->tenant->id && $job->scheduledFor !== null;
    });
});
