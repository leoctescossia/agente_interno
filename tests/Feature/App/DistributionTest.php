<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\Role;
use App\Domain\Webhooks\ConversationDistributor;
use App\Domain\Webhooks\Models\ConversationAssignment;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\TeamWebhooks;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

beforeEach(function () {
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant->fresh(), $fn);
    // Três atendentes no fluxo (gatilho → Bruno → resposta; os outros dois também vão à resposta) e a equipe da Marta.
    $this->flow = ($this->as)(fn () => AgentFlow::make(null, ['bruno' => ['name' => 'Bruno'], 'clara' => ['name' => 'Clara'], 'dora' => ['name' => 'Dora']]));
    $this->marta = ($this->as)(function () {
        $service = app(AgentService::class);
        $agent = $service->create(['key' => 'marta', 'name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'x', 'prompt' => 'x', 'provider_model_id' => $this->flow->model->id,
            'settings' => ['supervisiona' => array_map(fn ($a) => $a->id, array_values($this->flow->agents))]]);
        $service->publish($agent, 'teste');

        return app(TeamRoster::class)->find($agent->id);
    });
    $this->webhook = ($this->as)(fn () => app(TeamWebhooks::class)->save($this->marta, ['enabled' => true, 'wait_s' => 10]));
    $this->webhook->forceFill(['wait_s' => 0, 'distribution_enabled' => true])->saveQuietly();

    // Um cliente manda uma mensagem pelo webhook.
    $this->client = fn (string $wa, string $text = 'oi') => $this->postJson('/api/webhook/'.$this->webhook->token, [
        'messages' => [['id' => 'm-'.$wa.'-'.uniqid(), 'type' => 'text', 'body' => $text, 'sent_at' => '2026-12-21T10:00:00-03:00']],
        'contact' => ['wa_id' => $wa, 'ai_enabled' => true], 'number' => ['id' => 8],
    ]);
    // Roda todos os turnos que esperam (cada um chama o agente que o fluxo escolher).
    $this->drain = function (): void {
        $this->travel(20)->seconds();
        ($this->as)(function () {
            foreach (Turn::query()->where('status', 'collecting')->orderBy('created_at')->pluck('id') as $id) {
                $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Olá!']]));
                app(TurnOrchestrator::class)->run($id);
            }
        });
    };
    // Atendente de cada conversa, pelo nome (a chave do cliente é o wa_id no fim da chave da conversa).
    $this->assigned = fn () => ($this->as)(fn () => ConversationAssignment::query()->join('conversations', 'conversations.id', '=', 'conversation_assignments.conversation_id')
        ->orderBy('conversations.conversation_key')->get(['conversations.conversation_key as k', 'conversation_assignments.agent_id as a'])
        ->mapWithKeys(fn ($r) => [substr((string) $r->k, -4) => Agent::query()->find($r->a)->name])->all());
});

it('uma rajada de clientes se reparte parelha entre os atendentes, e cada um fica com quem o atendeu', function () {
    foreach (range(1, 6) as $i) {
        ($this->client)('55849999'.sprintf('%04d', $i))->assertOk();
    }
    ($this->drain)();

    $assigned = ($this->assigned)();
    expect($assigned)->toHaveCount(6)
        ->and(array_count_values($assigned))->toBe(['Bruno' => 2, 'Clara' => 2, 'Dora' => 2]);

    // O atendente que responde é o escolhido, não o primeiro do fluxo (Bruno).
    foreach (($this->as)(fn () => Conversation::query()->orderBy('conversation_key')->get()) as $conversation) {
        $state = ($this->as)(fn () => app(StateRepository::class)->load($conversation));
        expect($state->core['agente_responsavel'])->toBe(strtolower($assigned[substr($conversation->conversation_key, -4)]));
    }

    // Quem volta continua com o mesmo atendente, mesmo que os outros estejam mais livres.
    $before = ($this->assigned)();
    ($this->client)('558499990001', 'voltei')->assertOk();
    ($this->drain)();
    expect(($this->assigned)())->toBe($before)->and(($this->as)(fn () => ConversationAssignment::query()->count()))->toBe(6);
});

it('vai para o menos ocupado: conversa encerrada ou parada há tempo não pesa', function () {
    foreach (['0001', '0002', '0003'] as $wa) {
        ($this->client)('55849999'.$wa);
    }
    ($this->drain)();
    expect(array_count_values(($this->assigned)()))->toBe(['Bruno' => 1, 'Clara' => 1, 'Dora' => 1]);

    // Bruno encerra a conversa dele; o próximo cliente vai para ele (o único livre).
    ($this->as)(function () {
        $bruno = Agent::query()->where('name', 'Bruno')->value('id');
        $conversation = Conversation::query()->whereIn('id', ConversationAssignment::query()->where('agent_id', $bruno)->pluck('conversation_id'))->sole();
        $conversation->forceFill(['status' => ConversationStatus::Encerrada])->saveQuietly();
    });
    ($this->client)('558499990004');
    ($this->drain)();
    expect(array_count_values(($this->assigned)()))->toBe(['Bruno' => 2, 'Clara' => 1, 'Dora' => 1]);

    // Conversa sem mensagem além da janela (24 h) também deixa de contar.
    $this->travel(30)->hours();
    $loads = ($this->as)(fn () => app(ConversationDistributor::class)->loads($this->webhook->fresh(), Agent::query()->pluck('id')->all()));
    expect(array_sum($loads))->toBe(0);
});

it('atendente pausado não recebe cliente novo, mas quem já era dele continua com ele', function () {
    ($this->client)('558499990001');
    ($this->drain)();
    $first = ($this->assigned)()['0001'];
    $pausedId = ($this->as)(fn () => Agent::query()->where('name', $first)->value('id'));
    $this->webhook->forceFill(['distribution_paused' => [$pausedId]])->saveQuietly();

    foreach (['0002', '0003', '0004', '0005'] as $wa) {
        ($this->client)('55849999'.$wa);
    }
    ($this->drain)();

    $assigned = ($this->assigned)();
    expect($assigned['0001'])->toBe($first)
        ->and(array_count_values(array_diff_key($assigned, ['0001' => 1])))->not->toHaveKey($first);

    ($this->client)('558499990001', 'ainda sou eu');
    ($this->drain)();
    expect(($this->assigned)()['0001'])->toBe($first);
});

it('desligada, a distribuição não mexe no fluxo: todos caem no atendente de entrada', function () {
    $this->webhook->forceFill(['distribution_enabled' => false])->saveQuietly();
    foreach (['0001', '0002', '0003'] as $wa) {
        ($this->client)('55849999'.$wa);
    }
    ($this->drain)();

    expect(($this->as)(fn () => ConversationAssignment::query()->count()))->toBe(0);
    foreach (($this->as)(fn () => Conversation::query()->get()) as $conversation) {
        expect(($this->as)(fn () => app(StateRepository::class)->load($conversation))->core['agente_responsavel'])->toBe('bruno');
    }
});

it('a distribuição só se aplica a atendentes da equipe presentes no fluxo', function () {
    // Eva atende no fluxo, mas não é da equipe da Marta: nunca recebe cliente da distribuição.
    ($this->as)(function () {
        $service = app(AgentService::class);
        $eva = $service->create(['name' => 'Eva', 'role' => 'x', 'prompt' => 'x', 'provider_model_id' => $this->flow->model->id]);
        $service->publish($eva, 'teste');
    });
    foreach (range(1, 6) as $i) {
        ($this->client)('55849999'.sprintf('%04d', $i));
    }
    ($this->drain)();

    expect(array_count_values(($this->assigned)()))->toBe(['Bruno' => 2, 'Clara' => 2, 'Dora' => 2]);
});

it('configurações: o admin vê a carga de cada atendente, liga, pausa e muda o prazo; leitura não mexe', function () {
    foreach (['0001', '0002'] as $wa) {
        ($this->client)('55849999'.$wa);
    }
    ($this->drain)();
    $url = "/painel/{$this->tenant->slug}/configuracoes/distribuicao";
    $team = $this->marta->id();
    $clara = ($this->as)(fn () => Agent::query()->where('name', 'Clara')->value('id'));

    $this->actingAs(Panel::user(Role::Admin, tenant: $this->tenant));
    $this->get($url)->assertInertia(fn (Assert $p) => $p->component('Settings/Distribution')->where('teams.0.name', 'Equipe Marta')->where('teams.0.enabled', true)
        ->has('teams.0.agents', 3)->where('teams.0.agents.0.name', 'Bruno')->where('teams.0.agents.0.busy', 1)->where('teams.0.agents.0.received', 1)->where('teams.0.agents.2.busy', 0));

    $this->put("$url/$team", ['paused' => [$clara], 'window_h' => 48])->assertSessionHas('status');
    $this->put("$url/$team", ['enabled' => false])->assertSessionHas('status');
    $this->put("$url/$team", ['window_h' => 500])->assertSessionHasErrors('window_h');
    // Só pausa quem é da equipe: um id qualquer é ignorado.
    $this->put("$url/$team", ['paused' => [$clara, (string) Str::uuid()]]);

    $fresh = ($this->as)(fn () => TeamWebhook::query()->sole());
    expect($fresh->distribution_enabled)->toBeFalse()->and($fresh->distribution_window_h)->toBe(48)->and($fresh->distribution_paused)->toBe([$clara]);

    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->get($url)->assertForbidden();
    $this->put("$url/$team", ['enabled' => true])->assertForbidden();
});
