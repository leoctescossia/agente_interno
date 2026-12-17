<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentTestChat;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Supervision\TestSupervision;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SuperviseTestChatJob;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;
use Tests\Support\Panel;

function testReview(array $over = []): ChatResult
{
    $data = ['avaliacao' => 'grave', 'nota' => 4, 'resumo' => 'Clara inventou o prazo.',
        'retornos' => [['agente' => 'clara', 'tipo' => 'bronca', 'texto' => 'Não informe prazos sem consultar a base.']],
        'correcao_cliente' => ['Corrigindo: o prazo é de até 30 dias.'], ...$over];

    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 400, output: 60), ChatResult::STOP_END, 'fake-1');
}

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false, 'ane.local_mode' => true]);
    ['tenant' => $this->tenant] = $this->makeClient();
    app(TenantContext::class)->set($this->tenant);
    $this->flow = AgentFlow::make(agents: ['recepcao' => ['name' => 'Clara']]);
    $this->agent = $this->flow->agents['recepcao'];
    $service = app(AgentService::class);
    $this->supervisor = $service->create(['name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Supervisora', 'prompt' => 'Você é a supervisora.',
        'provider_model_id' => $this->flow->model->id, 'settings' => ['supervisiona' => [$this->agent->id], 'amostragem' => 10, 'corrigir_cliente' => true]]);
    $service->publish($this->supervisor, 'teste');
    $this->admin = Panel::user(Role::Admin, tenant: $this->tenant);
    $this->base = '/painel/'.$this->tenant->slug;
    $this->url = "{$this->base}/agentes/{$this->agent->id}";
    $this->runJobs = function () {
        foreach (Queue::pushed(SuperviseTestChatJob::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake();
    };
});

it('desligado (padrão), a conversa de teste não passa pela supervisão', function () {
    $this->flow->driver->push(FakeChatDriver::text('Leva 5 dias.'));
    $this->actingAs($this->admin)->postJson("{$this->url}/testar", ['text' => 'quanto tempo?'])->assertOk()->assertJsonPath('supervision', false);

    Queue::assertNotPushed(SuperviseTestChatJob::class);
});

it('ligada nas Configurações, a resposta é revisada, a bronca volta ao agente e a correção entra na conversa', function () {
    $this->actingAs($this->admin)->get("{$this->base}/configuracoes")->assertInertia(fn (Assert $p) => $p->component('Settings/Index')->where('localMode', true)->where('testSupervision', false));
    $this->actingAs($this->admin)->put("{$this->base}/configuracoes", ['test_supervision' => true])->assertSessionHas('status');
    expect(TestSupervision::enabled($this->tenant->fresh()))->toBeTrue();

    $this->flow->driver->push(FakeChatDriver::text('Leva 5 dias.'));
    $res = $this->actingAs($this->admin)->postJson("{$this->url}/testar", ['text' => 'quanto tempo leva?'])->assertOk()->assertJsonPath('supervision', true);
    $chatId = $res->json('chat.id');
    $replyId = $res->json('messages.1.id');
    Queue::assertPushed(SuperviseTestChatJob::class, 1); // sem amostragem nos testes

    $this->flow->driver->push(testReview());
    ($this->runJobs)();

    $review = SupervisionReview::query()->sole();
    expect($review->test_chat_id)->toBe($chatId)
        ->and($review->test_message_id)->toBe($replyId)
        ->and($review->execution_id)->toBeNull()
        ->and($review->verdict)->toBe('grave')
        ->and($review->correction_status)->toBe(SupervisionReview::CORRECTION_SENT);
    $brief = $this->flow->driver->requests[1]['request']->messages[0]->text;
    expect($brief)->toContain('Conversa de TESTE')->toContain('► Cliente: quanto tempo leva?')->toContain('► Atendimento: Leva 5 dias.');
    expect(AgentFeedback::query()->sole()->agent_id)->toBe($this->agent->id);

    // A correção entra na conversa, e a tela recebe a revisão junto da mensagem.
    $this->actingAs($this->admin)->getJson("{$this->url}/testes/{$chatId}")->assertOk()
        ->assertJsonPath('messages.2.origin', 'supervisao')
        ->assertJsonPath('messages.2.text', 'Corrigindo: o prazo é de até 30 dias.')
        ->assertJsonPath('reviews.0.messageId', $replyId)
        ->assertJsonPath('reviews.0.testAgentId', $this->agent->id);

    // Na próxima mensagem, a orientação da supervisão entra no prompt do agente, como no atendimento real.
    $this->flow->driver->push(FakeChatDriver::text('Até 30 dias.'));
    $this->actingAs($this->admin)->postJson("{$this->url}/testar", ['chat_id' => $chatId, 'text' => 'e então?'])->assertOk();
    expect($this->flow->driver->requests[2]['request']->system)->toContain('Orientações da supervisão')->toContain('Não informe prazos sem consultar a base.');

    // A tela de Supervisão lista a revisão de teste.
    $this->actingAs($this->admin)->get("{$this->base}/supervisao")->assertInertia(fn (Assert $p) => $p->where('reviews.0.testAgentId', $this->agent->id));
});

it('a correção não entra se a pessoa já mandou outra mensagem', function () {
    $tenant = $this->tenant;
    $tenant->forceFill(['settings' => ['testes' => ['supervisao' => true]]])->save();
    $this->flow->driver->push(FakeChatDriver::text('Leva 5 dias.'));
    $res = $this->actingAs($this->admin)->postJson("{$this->url}/testar", ['text' => 'prazo?'])->assertOk();
    $this->flow->driver->push(FakeChatDriver::text('Ok.'));
    $this->actingAs($this->admin)->postJson("{$this->url}/testar", ['chat_id' => $res->json('chat.id'), 'text' => 'obrigado'])->assertOk();

    // Só o primeiro job: revisa a primeira resposta depois de a conversa seguir.
    $first = Queue::pushed(SuperviseTestChatJob::class)->first();
    $this->flow->driver->push(testReview());
    app()->call([$first, 'handle']);

    expect(SupervisionReview::query()->sole()->correction_status)->toBe(SupervisionReview::CORRECTION_LATE)
        ->and(count(AgentTestChat::query()->sole()->messages))->toBe(4);
});

it('fora do modo local a opção não vale e não pode ser ligada', function () {
    config(['ane.local_mode' => false]);
    $this->tenant->forceFill(['settings' => ['testes' => ['supervisao' => true]]])->save();

    $this->actingAs($this->admin)->get("{$this->base}/configuracoes")->assertInertia(fn (Assert $p) => $p->where('localMode', false));
    $this->actingAs($this->admin)->put("{$this->base}/configuracoes", ['test_supervision' => true])->assertForbidden();
    $this->flow->driver->push(FakeChatDriver::text('Oi.'));
    $this->actingAs($this->admin)->postJson("{$this->url}/testar", ['text' => 'oi'])->assertOk()->assertJsonPath('supervision', false);
    Queue::assertNotPushed(SuperviseTestChatJob::class);

    $operator = Panel::user(Role::Operador, tenant: $this->tenant);
    $this->actingAs($operator)->get("{$this->base}/configuracoes")->assertForbidden();
});
