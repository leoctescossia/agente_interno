<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\FollowUp\FollowUp;
use App\Domain\FollowUp\FollowUpPlanner;
use App\Domain\Memory\StateRepository;
use App\Domain\Webhooks\TeamWebhooks;
use App\Jobs\SendFollowUpJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 13:00:00'); // segunda, 10h em São Paulo
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant->fresh(), $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(null, ['bruno' => ['name' => 'Bruno']]));
    [$this->seller, $this->webhook] = ($this->as)(function () {
        $service = app(AgentService::class);
        $seller = $service->create(['name' => 'Vendas', 'role' => 'x', 'prompt' => 'Você retoma leads.', 'provider_model_id' => $this->flow->model->id]);
        $service->publish($seller, 'teste');
        $boss = $service->create(['name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'x', 'prompt' => 'x', 'provider_model_id' => $this->flow->model->id,
            'settings' => ['supervisiona' => [$this->flow->agents['bruno']->id]]]);
        $service->publish($boss, 'teste');
        $webhook = app(TeamWebhooks::class)->save(app(TeamRoster::class)->find($boss->id), ['enabled' => true, 'wait_s' => 10, 'meta_token' => 'tok']);
        $webhook->forceFill(['wait_s' => 0, 'follow_up' => ['enabled' => true, 'agent_id' => $seller->id]])->saveQuietly();

        return [$seller, $webhook];
    });
    $this->say = function (string $text): void {
        $this->postJson('/api/webhook/'.$this->webhook->token, [
            'messages' => [['id' => 'm-'.uniqid(), 'type' => 'text', 'body' => $text]],
            'contact' => ['wa_id' => '5584999990000', 'ai_enabled' => true], 'number' => ['id' => 8, 'phone_number_id' => '123'],
        ])->assertOk();
        $this->travel(20)->seconds();
        ($this->as)(function () {
            $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Certo!']]));
            app(TurnOrchestrator::class)->run(Turn::query()->where('status', 'collecting')->value('id'));
        });
    };
    // O contato roda na fila longa: aqui os jobs despachados são executados em seguida.
    $this->tick = function (): int {
        Queue::fake([SendFollowUpJob::class]);
        $count = ($this->as)(fn () => app(FollowUpPlanner::class)->tick());
        Queue::pushed(SendFollowUpJob::class)->each(fn (SendFollowUpJob $job) => app()->call([$job, 'handle']));

        return $count;
    };
    $this->write = fn (bool $send = true, string $text = 'Posso reservar sua vaga hoje?') => $this->flow->driver->push(
        FakeChatDriver::text((string) json_encode(['enviar' => $send, 'mensagem' => $text, 'motivo' => 'pediu para parar'])));
    $this->followUp = fn () => ($this->as)(fn () => FollowUp::query()->sole());
});

it('fora das 24 h só sai com modelo aprovado; o agente assume a conversa quando o cliente responde', function () {
    ($this->say)('quero saber o preço');

    expect(($this->tick)())->toBe(0); // ainda não venceu

    $this->travel(1)->days();
    expect(($this->tick)())->toBe(0); // venceu, mas passou das 24 h e não há modelo
    Http::assertNothingSent();

    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'templates' => ['retomada'], 'template_variable' => true]])->save());
    ($this->write)(text: "Oi!\nPosso reservar sua vaga?");
    expect(($this->tick)())->toBe(1);

    Http::assertSent(fn ($r) => str_contains($r->url(), '/123/messages') && $r['type'] === 'template' && $r['template']['name'] === 'retomada'
        && $r['template']['components'][0]['parameters'][0]['text'] === 'Oi! Posso reservar sua vaga?');
    expect(($this->followUp)()->sent)->toBe(1)
        ->and(($this->tick)())->toBe(0) // o próximo só daqui a dois dias
        ->and(($this->as)(fn () => Message::query()->where('direction', 'out')->orderByDesc('received_at')->first()->content))->toContain('modelo aprovado: retomada');

    ($this->say)('quero sim');
    $request = $this->flow->driver->requests[array_key_last($this->flow->driver->requests)]['request'];
    expect($request->system)->toContain('Você retoma leads.')
        ->and($request->messages[0]->text)->toContain('Posso reservar sua vaga?');
    $conversation = ($this->as)(fn () => Conversation::query()->sole());
    expect(($this->as)(fn () => app(StateRepository::class)->load($conversation))->core['agente_responsavel'])->toBe($this->seller->key);
});

it('dentro das 24 h manda texto, e para quando o agente decide não insistir', function () {
    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'days' => [1, 3]]])->save());
    ($this->say)('vou pensar');
    $this->travel(1)->days();
    ($this->as)(fn () => Conversation::query()->update(['last_inbound_at' => now()->subHours(22)])); // ainda na janela
    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'days' => [0, 3]]])->save());

    ($this->write)();
    ($this->tick)();
    Http::assertSent(fn ($r) => $r['type'] === 'text' && $r['text']['body'] === 'Posso reservar sua vaga hoje?');

    $this->travel(3)->days();
    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'templates' => ['a', 'b'], 'template_variable' => true]])->save());
    ($this->write)(send: false);
    ($this->tick)();

    expect(($this->followUp)()->status)->toBe(FollowUp::STOPPED)->and(($this->followUp)()->sent)->toBe(1);
    Http::assertSentCount(1);
});

it('desligado, fora do horário ou em etapa encerrada: não manda nada', function () {
    ($this->say)('oi');
    $this->travel(1)->days();
    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'templates' => ['a'], 'skip_stages' => ['inicio']]])->save());
    expect(($this->tick)())->toBe(0);

    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'skip_stages' => [], 'start_hour' => 20, 'end_hour' => 21]])->save());
    expect(($this->tick)())->toBe(0);

    ($this->as)(fn () => $this->webhook->forceFill(['follow_up' => [...$this->webhook->follow_up, 'start_hour' => 9, 'end_hour' => 18, 'enabled' => false]])->save());
    expect(($this->tick)())->toBe(0);
    Http::assertNothingSent();
});
