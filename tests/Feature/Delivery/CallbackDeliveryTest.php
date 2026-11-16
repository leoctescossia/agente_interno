<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Callback\CallbackSigner;
use App\Domain\Delivery\DeliveryDispatcher;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\Models\DeliveryAttempt;
use App\Domain\Delivery\OutboxWriter;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\DeliverJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->freezeSecond();
    ['key' => $this->key, 'tenant' => $this->tenant, 'secret' => $this->secret] = $this->makeClient('https://caller.test/ane');
    $this->postMessage($this->key, $this->messagePayload());

    /** Cria uma entrega no outbox como o turno faria. */
    $this->outbox = fn (string $text = 'oi', bool $shadow = false) => $this->asTenant($this->tenant, fn () => DB::transaction(function () use ($text, $shadow) {
        $conversation = Conversation::query()->with('apiClient')->sole()->lockForUpdateFresh();

        return app(OutboxWriter::class)->write($conversation, Delivery::EVENT_RESPONSE_READY, [
            'in_reply_to' => ['ext-1'],
            'messages' => [['seq' => 1, 'type' => 'text', 'text' => $text, 'delay_ms' => 0]],
            'actions' => [],
            'state' => ['etapa' => null, 'status' => 'em_andamento'],
            'flow_version' => null,
        ], Turn::query()->first(), $shadow);
    }));
    $this->attempt = fn (string $id) => $this->asTenant($this->tenant, fn () => app(DeliveryDispatcher::class)->attempt($id));
    $this->fresh = fn (string $id) => $this->asTenant($this->tenant, fn () => Delivery::query()->find($id));
});

it('envia o callback assinado com HMAC e os cabeçalhos do contrato', function () {
    Http::fake(['caller.test/*' => Http::response('ok', 200)]);
    $delivery = ($this->outbox)('Olá, tudo bem?');

    expect(($this->attempt)($delivery->id))->toBeNull();

    Http::assertSent(function (Request $request) use ($delivery) {
        $body = $request->body();

        return $request->url() === 'https://caller.test/ane'
            && $request->header('Ane-Delivery-Id')[0] === $delivery->id
            && $request->header('Ane-Event')[0] === 'response.ready'
            && $request->header('Ane-Delivery-Seq')[0] === '1'
            && CallbackSigner::verify($request->header('Ane-Signature')[0], $body, $this->secret)
            && json_decode($body, true)['messages'][0]['text'] === 'Olá, tudo bem?';
    });

    $fresh = ($this->fresh)($delivery->id);
    expect($fresh->status)->toBe(DeliveryStatus::Delivered)
        ->and($fresh->attempts)->toBe(1)
        ->and($fresh->last_http_status)->toBe(200);
});

it('a assinatura não confere com outro segredo, corpo alterado ou timestamp velho', function () {
    $header = CallbackSigner::header(['s1'], 1_000_000, '{"a":1}');

    expect(CallbackSigner::verify($header, '{"a":1}', 's1', now: 1_000_100))->toBeTrue()
        ->and(CallbackSigner::verify($header, '{"a":1}', 's2', now: 1_000_100))->toBeFalse()
        ->and(CallbackSigner::verify($header, '{"a":2}', 's1', now: 1_000_100))->toBeFalse()
        ->and(CallbackSigner::verify($header, '{"a":1}', 's1', now: 1_000_400))->toBeFalse();
});

it('assina com os dois segredos durante a rotação', function () {
    $header = CallbackSigner::header(['novo', 'antigo'], 100, 'x');

    expect(CallbackSigner::verify($header, 'x', 'novo', now: 100))->toBeTrue()
        ->and(CallbackSigner::verify($header, 'x', 'antigo', now: 100))->toBeTrue();
});

it('em falha agenda nova tentativa com backoff exponencial e registra cada tentativa', function () {
    Http::fake(['caller.test/*' => Http::response('erro', 503)]);
    $delivery = ($this->outbox)();

    expect(($this->attempt)($delivery->id))->toBe(10);
    $fresh = ($this->fresh)($delivery->id);
    expect($fresh->status)->toBe(DeliveryStatus::Failed)
        ->and($fresh->last_error)->toBe('http_503')
        ->and($fresh->next_attempt_at->equalTo(now()->addSeconds(10)))->toBeTrue();

    // antes do horário, não reenvia
    expect(($this->attempt)($delivery->id))->toBeGreaterThan(0);
    Http::assertSentCount(1);

    $this->travel(11)->seconds();
    expect(($this->attempt)($delivery->id))->toBe(30);
    $this->asTenant($this->tenant, fn () => expect(DeliveryAttempt::query()->count())->toBe(2));
});

it('vira dead-letter depois de esgotar as tentativas', function () {
    config(['ane.delivery.backoff_s' => [1, 1]]);
    Http::fake(['caller.test/*' => Http::response('erro', 500)]);
    $delivery = ($this->outbox)();

    foreach (range(1, 3) as $_) {
        ($this->attempt)($delivery->id);
        $this->travel(2)->seconds();
    }

    expect(($this->fresh)($delivery->id)->status)->toBe(DeliveryStatus::Dead);
    expect(($this->attempt)($delivery->id))->toBeNull();
    Http::assertSentCount(3);
});

it('trata erro de conexão como falha recuperável', function () {
    Http::fake(fn () => throw new ConnectionException('recusada'));
    $delivery = ($this->outbox)();

    expect(($this->attempt)($delivery->id))->toBe(10)
        ->and(($this->fresh)($delivery->id)->last_error)->toContain('conexao');
});

it('mantém a ordem por conversa: a segunda entrega espera a primeira', function () {
    Http::fake(['caller.test/*' => Http::sequence()->push('erro', 500)->push('ok', 200)->push('ok', 200)]);
    $first = ($this->outbox)('primeira');
    $second = ($this->outbox)('segunda');

    ($this->attempt)($first->id); // falha → failed, bloqueia a segunda
    expect(($this->attempt)($second->id))->toBe(2);
    Http::assertSentCount(1);

    $this->travel(11)->seconds();
    ($this->attempt)($first->id);
    ($this->attempt)($second->id);

    expect(($this->fresh)($second->id)->status)->toBe(DeliveryStatus::Delivered);
    $texts = collect(Http::recorded())->map(fn ($pair) => json_decode($pair[0]->body(), true)['messages'][0]['text'])->all();
    expect($texts)->toBe(['primeira', 'primeira', 'segunda']);
});

it('não segura a fila para sempre: passado o timeout de ordem, a seguinte é enviada', function () {
    Http::fake(['caller.test/*' => Http::sequence()->push('erro', 500)->push('ok', 200)]);
    $first = ($this->outbox)('primeira');
    $second = ($this->outbox)('segunda');
    ($this->attempt)($first->id);

    $this->travel(901)->seconds();

    expect(($this->attempt)($second->id))->toBeNull()
        ->and(($this->fresh)($second->id)->status)->toBe(DeliveryStatus::Delivered);
});

it('não segue redirecionamentos do callback', function () {
    Http::fake(['caller.test/*' => Http::response('', 302, ['Location' => 'https://outro.test'])]);
    $delivery = ($this->outbox)();

    ($this->attempt)($delivery->id);

    expect(($this->fresh)($delivery->id)->status)->toBe(DeliveryStatus::Failed);
    Http::assertSentCount(1);
});

it('cliente sem callback_url: a entrega fica skipped e disponível só por GET', function () {
    ['key' => $key, 'tenant' => $tenant] = $this->makeClient(null);
    $this->postMessage($key, $this->messagePayload());

    $delivery = $this->asTenant($tenant, fn () => DB::transaction(fn () => app(OutboxWriter::class)->write(
        Conversation::query()->sole()->lockForUpdateFresh(), Delivery::EVENT_RESPONSE_READY, ['messages' => []], null, false
    )));

    expect($delivery->status)->toBe(DeliveryStatus::Skipped);
});

it('o job de entrega reagenda a si mesmo quando há retentativa', function () {
    Http::fake(['caller.test/*' => Http::response('erro', 503)]);
    $delivery = ($this->outbox)();
    Queue::fake();

    (new DeliverJob($this->tenant->id, $delivery->id))->handle(app(TenantContext::class), app(DeliveryDispatcher::class));

    Queue::assertPushed(DeliverJob::class, fn (DeliverJob $job) => $job->deliveryId === $delivery->id && $job->delay !== null);
});

it('o payload do callback fica criptografado no banco', function () {
    $delivery = ($this->outbox)('dado sensível');

    expect(DB::table('deliveries')->where('id', $delivery->id)->value('payload'))->not->toContain('sensível');
});
