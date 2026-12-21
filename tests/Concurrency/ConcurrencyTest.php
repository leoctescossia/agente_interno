<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\MessageIngestor;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\ConversationAssignment;
use App\Domain\Webhooks\TeamWebhooks;
use Tests\Support\AgentFlow;

beforeEach(function () {
    ['tenant' => $this->tenant, 'client' => $this->client] = $this->makeClient();
    $this->as = fn (Closure $fn) => app(TenantContext::class)->runAs($this->tenant, $fn);
    $this->payload = fn (string $id, string $text = 'oi') => json_encode([
        'message_id' => $id, 'conversation_key' => 'conta1:+5584999990000', 'timestamp' => '2026-11-19T10:00:00-03:00', 'text' => $text,
    ]);
});

it('o mesmo message_id enviado por 8 processos ao mesmo tempo vira uma única mensagem', function () {
    $results = $this->parallel(array_fill(0, 8, ['ingest', $this->tenant->id, $this->client->id, ($this->payload)('dup-1')]));

    expect(array_column($results, 'ok'))->each->toBeTrue()
        ->and(array_unique(array_column($results, 'message_id')))->toHaveCount(1)
        ->and(array_sum(array_map(fn ($r) => (int) $r['created'], $results)))->toBe(1)
        ->and(($this->as)(fn () => Message::query()->count()))->toBe(1);
});

it('mensagens diferentes simultâneas na mesma conversa nova: uma conversa, seq sem repetição, um turno aberto', function () {
    $commands = [];
    for ($i = 1; $i <= 8; $i++) {
        $commands[] = ['ingest', $this->tenant->id, $this->client->id, ($this->payload)("m-$i", "mensagem $i")];
    }

    $results = $this->parallel($commands);

    $seqs = array_column($results, 'seq');
    sort($seqs);
    [$conversations, $turns, $messages] = ($this->as)(fn () => [
        Conversation::query()->get(), Turn::query()->get(), Message::query()->get(),
    ]);

    expect(array_column($results, 'ok'))->each->toBeTrue()
        ->and($seqs)->toBe(range(1, 8))
        ->and($conversations)->toHaveCount(1)
        ->and($conversations->first()->last_seq)->toBe(8)
        ->and($turns)->toHaveCount(1)
        ->and($turns->first()->status)->toBe(TurnStatus::Collecting)
        ->and([$turns->first()->input_from_seq, $turns->first()->input_to_seq])->toBe([1, 8])
        ->and($messages->pluck('turn_id')->unique()->all())->toBe([$turns->first()->id]);
});

it('o mesmo turno executado por 4 workers ao mesmo tempo é confirmado uma vez, com uma resposta e uma entrega', function () {
    $turnId = ($this->as)(function () {
        $result = app(MessageIngestor::class)->ingest($this->client, json_decode(($this->payload)('t-1'), true));
        Turn::query()->whereKey($result->message->turn_id)->update(['debounce_deadline' => now()->subMinute()]);

        return $result->message->turn_id;
    });

    $results = $this->parallel(array_fill(0, 4, ['turn', $this->tenant->id, $turnId]));

    expect(array_column($results, 'ok'))->each->toBeTrue();
    [$turn, $outbound, $deliveries] = ($this->as)(fn () => [
        Turn::query()->findOrFail($turnId),
        Message::query()->where('direction', 'out')->count(),
        Delivery::query()->count(),
    ]);
    expect($turn->status)->toBe(TurnStatus::Committed)
        ->and($turn->attempts)->toBe(1)
        ->and($outbound)->toBe(1)
        ->and($deliveries)->toBe(1);
});

it('12 clientes novos escolhidos ao mesmo tempo, por 12 processos, se repartem 4 a 4 entre 3 atendentes', function () {
    [$ids, $conversations] = ($this->as)(function () {
        $flow = AgentFlow::make(null, ['bruno' => ['name' => 'Bruno'], 'clara' => ['name' => 'Clara'], 'dora' => ['name' => 'Dora']]);
        $service = app(AgentService::class);
        $ids = array_values(array_map(fn ($a) => $a->id, $flow->agents));
        $marta = $service->create(['key' => 'marta', 'name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'x', 'prompt' => 'x', 'provider_model_id' => $flow->model->id, 'settings' => ['supervisiona' => $ids]]);
        $service->publish($marta, 'teste');
        $webhook = app(TeamWebhooks::class)->save(app(TeamRoster::class)->find($marta->id), ['enabled' => true]);
        $webhook->forceFill(['distribution_enabled' => true])->saveQuietly();
        $conversations = [];
        foreach (range(1, 12) as $i) {
            $conversations[] = Conversation::create(['api_client_id' => $webhook->api_client_id, 'conversation_key' => "wh-x:8-5584999900$i"])->id;
        }

        return [$ids, $conversations];
    });

    $results = $this->parallel(array_map(fn (string $id) => ['distribute', $this->tenant->id, $id, json_encode($ids)], $conversations));

    $chosen = array_column($results, 'agent');
    expect(array_column($results, 'ok'))->each->toBeTrue()
        ->and(array_count_values($chosen))->each->toBe(4)
        ->and($chosen)->toHaveCount(12)
        ->and(($this->as)(fn () => ConversationAssignment::query()->count()))->toBe(12);
});
