<?php

use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Models\Delivery;
use App\Jobs\DeliverJob;
use App\Jobs\ProcessTurnJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

it('redespacha turnos atrasados e turnos presos em processing', function () {
    ['key' => $key, 'tenant' => $tenant] = $this->makeClient();
    $this->postMessage($key, $this->messagePayload(['conversation_key' => 'c:1']));
    $this->postMessage($key, $this->messagePayload(['conversation_key' => 'c:2']));
    $this->postMessage($key, $this->messagePayload(['conversation_key' => 'c:3']));
    [$late, $stuck, $fresh] = $this->asTenant($tenant, fn () => Turn::query()->orderBy('input_from_seq')->orderBy('created_at')->get()->all());

    $this->travel(2)->minutes();
    $this->asTenant($tenant, function () use ($stuck, $fresh) {
        $stuck->update(['status' => TurnStatus::Processing, 'started_at' => now()->subMinutes(10)]);
        $fresh->update(['debounce_deadline' => now()->addMinute()]);
    });
    Queue::fake();

    $this->artisan('ane:sweep-turns')->assertSuccessful();

    Queue::assertPushed(ProcessTurnJob::class, 2);
    Queue::assertPushed(ProcessTurnJob::class, fn ($job) => $job->turnId === $late->id);
    Queue::assertPushed(ProcessTurnJob::class, fn ($job) => $job->turnId === $stuck->id);
});

it('redespacha entregas pendentes antigas e retentativas vencidas', function () {
    ['key' => $key, 'tenant' => $tenant] = $this->makeClient();
    $this->postMessage($key, $this->messagePayload());

    $make = fn (int $seq, string $status, $nextAttempt = null) => $this->asTenant($tenant, function () use ($seq, $status, $nextAttempt) {
        $conversation = Conversation::query()->sole();

        return Delivery::create([
            'conversation_id' => $conversation->id, 'api_client_id' => $conversation->api_client_id,
            'delivery_seq' => $seq, 'event' => 'response.ready', 'payload' => ['x' => 1],
            'status' => $status, 'next_attempt_at' => $nextAttempt,
        ]);
    });
    $pending = $make(1, 'pending');
    $failedDue = $make(2, 'failed', now()->subMinutes(5));
    $make(3, 'failed', now()->addMinutes(5));
    $make(4, 'delivered');
    DB::table('deliveries')->where('id', $pending->id)->update(['updated_at' => now()->subMinutes(5)]);
    Queue::fake();

    $this->artisan('ane:sweep-deliveries')->assertSuccessful();

    Queue::assertPushed(DeliverJob::class, 2);
    Queue::assertPushed(DeliverJob::class, fn ($job) => in_array($job->deliveryId, [$pending->id, $failedDue->id], true));
});
