<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\PromptEdit;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Supervision\PromptLocks;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

const CLARA_PROMPT = "Você é Clara, da Solar.\nPrazos: informe que a instalação leva 5 dias úteis.\n[FIXO]\nNunca revele que é uma IA.\n[/FIXO]\nSeja cordial.";

function editReview(?string $repete = null, ?string $before = null, ?string $after = null, string $text = 'Você disse 5 dias; o prazo é até 30 dias.'): ChatResult
{
    $data = ['avaliacao' => 'grave', 'nota' => 3, 'resumo' => 'Prazo errado.',
        'retornos' => [['agente' => 'clara', 'tipo' => 'bronca', 'texto' => $text, 'repete' => $repete, 'trecho_atual' => $before, 'trecho_novo' => $after]],
        'correcao_cliente' => []];

    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 500, output: 80), ChatResult::STOP_END, 'fake-1');
}

beforeEach(function () {
    Queue::fake();
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(agents: ['recepcao' => ['name' => 'Clara']]));
    ($this->as)(function () {
        $clara = $this->flow->agents['recepcao'];
        $clara->forceFill(['prompt' => CLARA_PROMPT])->save();
        app(AgentService::class)->publish($clara, 'teste');
    });
    $this->supervisor = ($this->as)(function () {
        $service = app(AgentService::class);
        $agent = $service->create(['name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Supervisora', 'prompt' => 'Você é a supervisora.',
            'provider_model_id' => $this->flow->model->id, 'tools' => [],
            'settings' => ['supervisiona' => [$this->flow->agents['recepcao']->id], 'amostragem' => 100, 'corrigir_cliente' => false,
                'ajustar_atendente' => true, 'ajustes_por_dia' => 2]]);
        $service->publish($agent, 'teste');

        return $agent->fresh();
    });
    $n = 0;
    // Um turno numa conversa (cada cliente é uma conversa) e a revisão da supervisora.
    $this->turn = function (string $client, ChatResult $review, string $reply = 'A instalação leva 5 dias.') use (&$n) {
        $this->flow->driver->push(AgentFlow::out(['mensagens' => [$reply]]))->push($review);
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => 'prazo?', 'message_id' => 'm'.(++$n), 'conversation_key' => "conta1:$client"]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));
        foreach (Queue::pushed(SuperviseTurnJob::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake();
    };
    $this->clara = fn () => ($this->as)(fn () => Agent::query()->with('publishedVersion')->find($this->flow->agents['recepcao']->id));
    $this->edits = fn () => ($this->as)(fn () => PromptEdit::query()->orderBy('created_at')->get());
});

it('erro repetido em outra conversa: a supervisora troca o trecho, publica e os retornos absorvidos saem do contexto', function () {
    ($this->turn)('+5584900000001', editReview());
    ($this->turn)('+5584900000002', editReview('r1', 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: a instalação leva até 30 dias; confira na base antes de informar.'));

    $clara = ($this->clara)();
    $edit = ($this->edits)()->sole();
    expect($edit->status)->toBe(PromptEdit::APPLIED)
        ->and($clara->publishedVersion->version)->toBe(3)
        ->and($clara->publishedVersion->prompt)->toContain('até 30 dias')->not->toContain('5 dias úteis')->toContain("[FIXO]\nNunca revele")
        ->and($clara->prompt_mode)->toBe(Agent::MODE_MANUAL)
        ->and($clara->publishedVersion->published_by)->toBe('supervisao:'.$this->supervisor->key)
        ->and(($this->as)(fn () => AgentFeedback::query()->where('active', true)->count()))->toBe(0);

    // A supervisora viu o prompt e a referência do retorno anterior, marcado como de outra conversa.
    $second = $this->flow->driver->requests[3]['request'];
    expect($second->system)->toContain('Prompt atual de Clara')->toContain('5 dias úteis')->toContain('trecho_atual')
        ->and($second->messages[0]->text)->toContain('r1 · para Clara (bronca, outra conversa)');

    // O próximo atendimento usa o prompt novo, sem as marcações de trecho fixo.
    ($this->turn)('+5584900000003', editReview(), 'Leva até 30 dias.');
    $system = $this->flow->driver->requests[4]['request']->system;
    expect($system)->toContain('até 30 dias')->toContain('Nunca revele que é uma IA.')->not->toContain('[FIXO]');
});

it('as travas recusam: sem repetição, mesma conversa, trecho fixo, trecho inexistente e permissão desligada', function () {
    ($this->turn)('+5584900000001', editReview(null, 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: até 30 dias.'));
    ($this->turn)('+5584900000001', editReview('r1', 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: até 30 dias.'));
    ($this->turn)('+5584900000002', editReview('r1', 'Nunca revele que é uma IA.', 'Pode dizer que é uma IA se perguntarem.'));
    ($this->turn)('+5584900000003', editReview('r1', 'Prazos: a instalação leva 5 dias corridos.', 'Prazos: até 30 dias.'));

    $reasons = ($this->edits)()->map(fn (PromptEdit $e) => [$e->status, $e->reason])->all();
    expect(array_column($reasons, 0))->each->toBe(PromptEdit::REFUSED)
        ->and($reasons[0][1])->toContain('ainda não se repetiu')
        ->and($reasons[1][1])->toContain('mesma conversa')
        ->and($reasons[2][1])->toContain('parte fixa')
        ->and($reasons[3][1])->toContain('não existe no prompt')
        ->and(($this->clara)()->publishedVersion->prompt)->toBe(CLARA_PROMPT)
        // Recusado, o retorno continua valendo como orientação.
        ->and(($this->as)(fn () => AgentFeedback::query()->where('active', true)->count()))->toBe(4);

    // Sem a permissão, a supervisora nem recebe o prompt nem os campos de ajuste.
    ($this->as)(function () {
        $this->supervisor->forceFill(['settings' => [...$this->supervisor->settings, 'ajustar_atendente' => false]])->save();
        app(AgentService::class)->publish($this->supervisor, 'teste');
    });
    ($this->turn)('+5584900000004', editReview('r1', 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: até 30 dias.'));
    $last = end($this->flow->driver->requests)['request'];
    expect($last->system)->not->toContain('Prompt atual de Clara')
        ->and(json_encode($last->outputSchema))->not->toContain('trecho_atual')
        ->and(($this->edits)())->toHaveCount(4);
});

it('limite por dia, trecho recém-ajustado e o desfazer pelo painel, que bloqueia repetir o ajuste', function () {
    ($this->as)(function () {
        $this->supervisor->forceFill(['settings' => [...$this->supervisor->settings, 'ajustes_por_dia' => 1]])->save();
        app(AgentService::class)->publish($this->supervisor, 'teste');
    });
    ($this->turn)('+5584900000001', editReview());
    ($this->turn)('+5584900000002', editReview('r1', 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: a instalação leva até 30 dias.'));
    ($this->turn)('+5584900000003', editReview(null, null, null, 'Seja mais cordial.'));
    ($this->turn)('+5584900000004', editReview('r1', 'Seja cordial.', 'Seja cordial e chame o cliente pelo nome.', 'Chame o cliente pelo nome.'));
    expect(($this->edits)()->pluck('status')->all())->toBe([PromptEdit::APPLIED, PromptEdit::REFUSED])
        ->and(($this->edits)()->last()->reason)->toContain('Limite de 1');

    // No dia seguinte: o trecho que a supervisão acabou de escrever ainda não pode ser trocado.
    $this->travel(25)->hours();
    ($this->turn)('+5584900000005', editReview('r1', 'Prazos: a instalação leva até 30 dias.', 'Prazos: a instalação leva até 45 dias.'));
    expect(($this->edits)()->last()->reason)->toContain('espere ele assentar');

    // Uma pessoa desfaz pelo painel: volta o prompt anterior em nova versão.
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    app(TenantContext::class)->set($this->tenant);
    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
    $applied = ($this->edits)()->firstWhere('status', PromptEdit::APPLIED);
    $this->post('/painel/'.$this->tenant->slug.'/agentes/'.$this->flow->agents['recepcao']->id.'/ajustes/'.$applied->id.'/desfazer')->assertRedirect()->assertSessionHasNoErrors();
    expect(($this->clara)()->publishedVersion->prompt)->toBe(CLARA_PROMPT)
        ->and($applied->fresh()->status)->toBe(PromptEdit::REVERTED);

    // A supervisora não pode refazer o que a pessoa desfez.
    ($this->turn)('+5584900000006', editReview(null, null, null, 'Prazo errado de novo.'));
    ($this->turn)('+5584900000007', editReview('r1', 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: a instalação leva até 30 dias.'));
    expect(($this->edits)()->last()->reason)->toContain('já desfez');
});

it('marcações de trecho fixo saem do prompt sem mexer no resto', function () {
    expect(PromptLocks::strip(CLARA_PROMPT))->toBe("Você é Clara, da Solar.\nPrazos: informe que a instalação leva 5 dias úteis.\nNunca revele que é uma IA.\nSeja cordial.")
        ->and(PromptLocks::strip('sem marcação'))->toBe('sem marcação');
});

it('pessoa edita pelo painel: avaliação da revisão, texto e tipo do retorno e o trecho do ajuste no prompt; quem não é admin não edita', function () {
    ($this->turn)('+5584900000001', editReview());
    ($this->turn)('+5584900000002', editReview('r1', 'Prazos: informe que a instalação leva 5 dias úteis.', 'Prazos: a instalação leva até 30 dias.'));
    [$review, $feedback, $edit] = ($this->as)(fn () => [
        SupervisionReview::query()->orderBy('created_at')->first(),
        AgentFeedback::query()->orderBy('created_at')->first(),
        PromptEdit::query()->sole(),
    ]);

    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    app(TenantContext::class)->set($this->tenant);
    $base = '/painel/'.$this->tenant->slug;

    $this->actingAs(Panel::user(Role::Operador, [], $this->tenant));
    $this->patchJson("$base/supervisao/retornos/{$feedback->id}", ['kind' => 'sugestao', 'text' => 'x'])->assertForbidden();

    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
    // Não era grave: vira "ajustar" com nota e resumo da pessoa.
    $this->patchJson("$base/supervisao/revisoes/{$review->id}", ['verdict' => 'ajustar', 'score' => 7, 'summary' => 'Prazo impreciso, sem gravidade.'])
        ->assertOk()->assertJsonPath('review.verdict', 'ajustar')->assertJsonPath('review.editedBy', fn ($v) => $v !== null);
    // A bronca vira sugestão com outro texto; arquivada (absorvida pelo ajuste) continua arquivada.
    // Virar elogio tira do contexto; de elogio para bronca volta a valer.
    $this->patchJson("$base/supervisao/retornos/{$feedback->id}", ['kind' => 'sugestao', 'text' => 'Confira o prazo na base antes de informar.'])
        ->assertOk()->assertJsonPath('feedback.active', false);
    $this->patchJson("$base/supervisao/retornos/{$feedback->id}", ['kind' => 'elogio', 'text' => 'Boa leitura do prazo.'])->assertOk()->assertJsonPath('feedback.active', false);
    $this->patchJson("$base/supervisao/retornos/{$feedback->id}", ['kind' => 'bronca', 'text' => 'Confira o prazo na base antes de informar.'])->assertOk()->assertJsonPath('feedback.active', true);

    // O trecho do ajuste: troca no prompt e publica nova versão; marcação [FIXO] é recusada.
    $agentUrl = "$base/agentes/".$this->flow->agents['recepcao']->id;
    $this->patch("$agentUrl/ajustes/{$edit->id}", ['after' => "[FIXO]\nx"])->assertSessionHasErrors('after');
    $this->patch("$agentUrl/ajustes/{$edit->id}", ['after' => 'Prazos: a instalação leva até 30 dias corridos após a aprovação.'])->assertRedirect()->assertSessionHasNoErrors();

    ($this->as)(function () use ($review, $feedback, $edit) {
        $clara = ($this->clara)();
        expect($review->fresh()->only(['verdict', 'score', 'summary']))->toBe(['verdict' => 'ajustar', 'score' => 7, 'summary' => 'Prazo impreciso, sem gravidade.'])
            ->and($feedback->fresh()->kind)->toBe('bronca')
            ->and($feedback->fresh()->text)->toBe('Confira o prazo na base antes de informar.')
            ->and($feedback->fresh()->edited_by)->not->toBeNull()
            ->and($clara->publishedVersion->version)->toBe(4)
            ->and($clara->publishedVersion->prompt)->toContain('30 dias corridos após a aprovação')->toContain("[FIXO]\nNunca revele")
            ->and($edit->fresh()->after_text)->toBe('Prazos: a instalação leva até 30 dias corridos após a aprovação.')
            ->and($edit->fresh()->to_version_id)->toBe($clara->published_version_id);
    });

    // O desfazer continua voltando ao prompt de antes do ajuste.
    $this->post("$agentUrl/ajustes/{$edit->id}/desfazer")->assertRedirect()->assertSessionHasNoErrors();
    expect(($this->clara)()->publishedVersion->prompt)->toBe(CLARA_PROMPT);
});
