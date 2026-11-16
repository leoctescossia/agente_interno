<?php

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\HumanHandoff;
use App\Domain\Conversation\Models\Turn;
use App\Jobs\ProcessTurnJob;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->url = '/api/v1/conversations/'.rawurlencode('conta1:+5584999990000');
});

it('mostra o estado da conversa (chave com percent-encoding)', function () {
    $this->postMessage($this->key, $this->messagePayload());

    $this->withToken($this->key)->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('conversation_key', 'conta1:+5584999990000')
        ->assertJsonPath('status', 'em_andamento')
        ->assertJsonPath('last_seq', 1)
        ->assertJsonPath('etapa', null);
});

it('devolve 404 para conversa inexistente e 400 para chave fora do formato', function () {
    $this->withToken($this->key)->getJson('/api/v1/conversations/conta1:nada')->assertStatus(404)->assertJsonPath('code', 'not_found');
    $this->withToken($this->key)->getJson('/api/v1/conversations/SEM_FORMATO')->assertStatus(400)->assertJsonPath('code', 'invalid_conversation_key');
});

it('handoff silencia o bot, descarta o turno aberto e é idempotente', function () {
    $this->postMessage($this->key, $this->messagePayload());

    $this->withToken($this->key)->postJson($this->url.'/handoff', ['reason' => 'atendente_assumiu', 'agent' => 'ana'])
        ->assertOk()->assertJsonPath('status', 'humano');
    $this->withToken($this->key)->postJson($this->url.'/handoff')->assertOk()->assertJsonPath('status', 'humano');

    $this->asTenant($this->tenant, function () {
        expect(HumanHandoff::query()->count())->toBe(1)
            ->and(HumanHandoff::query()->sole()->agent)->toBe('ana')
            ->and(Turn::query()->sole()->status)->toBe(TurnStatus::Discarded);
    });
});

it('resume devolve ao bot preservando o histórico; com reply_now processa o que chegou no handoff', function () {
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'antes']));
    $this->withToken($this->key)->postJson($this->url.'/handoff')->assertOk();
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'durante1']))->assertJsonPath('status', 'no_reply');
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'durante2']));
    Queue::fake();

    $this->withToken($this->key)->postJson($this->url.'/resume', ['reply_now' => true])
        ->assertOk()->assertJsonPath('status', 'em_andamento');

    $this->asTenant($this->tenant, function () {
        $turn = Turn::query()->where('status', TurnStatus::Collecting)->sole();
        expect($turn->input_from_seq)->toBe(2)->and($turn->input_to_seq)->toBe(3)
            ->and(HumanHandoff::query()->sole()->resumed_at)->not->toBeNull();
    });
    Queue::assertPushed(ProcessTurnJob::class, 1);

    // idempotente
    $this->withToken($this->key)->postJson($this->url.'/resume')->assertOk();
});

it('resume sem reply_now espera a próxima mensagem do cliente', function () {
    $this->postMessage($this->key, $this->messagePayload());
    $this->withToken($this->key)->postJson($this->url.'/handoff');
    $this->postMessage($this->key, $this->messagePayload(['message_id' => 'durante']));

    $this->withToken($this->key)->postJson($this->url.'/resume')->assertOk();

    $this->asTenant($this->tenant, fn () => expect(Turn::query()->where('status', TurnStatus::Collecting)->count())->toBe(0));
});

it('recusa handoff e resume de conversa encerrada com 409', function () {
    $this->postMessage($this->key, $this->messagePayload());
    $this->asTenant($this->tenant, fn () => Conversation::query()->update(['status' => ConversationStatus::Encerrada->value]));

    $this->withToken($this->key)->postJson($this->url.'/handoff')->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
    $this->withToken($this->key)->postJson($this->url.'/resume')->assertStatus(409);
});

it('valida o corpo do handoff', function () {
    $this->postMessage($this->key, $this->messagePayload());

    $this->withToken($this->key)->postJson($this->url.'/handoff', ['reason' => str_repeat('x', 201)])
        ->assertStatus(422)->assertJsonPath('errors.0.field', 'reason');
});
