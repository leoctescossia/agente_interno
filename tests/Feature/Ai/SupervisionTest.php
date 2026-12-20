<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Supervision\Supervisor;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;
use Tests\Support\FakeLlmProvider;
use Tests\Support\MediaScenario;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia;

function review(array $over = []): ChatResult
{
    $data = ['avaliacao' => 'grave', 'nota' => 3, 'resumo' => 'Clara informou o prazo errado.',
        'retornos' => [['agente' => 'clara', 'tipo' => 'bronca', 'texto' => 'Você disse 5 dias; o prazo é 30 dias. Confira a base antes de informar prazos.']],
        'correcao_cliente' => ['Corrigindo o que eu disse: a instalação leva até 30 dias, não 5.'], ...$over];

    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 500, output: 80), ChatResult::STOP_END, 'fake-1');
}

beforeEach(function () {
    // Estes testes cobrem a revisão DEPOIS do envio (com a revisão antes do envio desligada); a de antes, D-139, em SupervisionBeforeSendTest.
    config(['ane.supervision.before_send' => false]);
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(agents: ['recepcao' => ['name' => 'Clara']]));
    $this->supervisor = ($this->as)(function () {
        $service = app(AgentService::class);
        $agent = $service->create(['name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Supervisora', 'prompt' => 'Você é a supervisora.',
            'provider_model_id' => $this->flow->model->id, 'tools' => ['base_conhecimento'],
            'settings' => ['supervisiona' => [$this->flow->agents['recepcao']->id], 'amostragem' => 100, 'corrigir_cliente' => true]]);
        $service->publish($agent, 'teste');

        return $agent->fresh();
    });
    $n = 0;
    $this->say = function (string $text) use (&$n) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text, 'message_id' => 'm'.(++$n)]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

        return $id;
    };
    // Roda os jobs de supervisão enfileirados (os testes usam Queue::fake).
    $this->supervise = function () {
        $jobs = Queue::pushed(SuperviseTurnJob::class);
        foreach ($jobs as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake();
    };
});

it('a supervisora revisa o turno, dá bronca na Clara, corrige o cliente e a bronca entra nos próximos atendimentos', function () {
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['A instalação leva 5 dias.']]));
    $this->flow->driver->push(review());
    ($this->say)('quanto tempo leva a instalação?');

    Queue::assertPushed(SuperviseTurnJob::class, 1);
    ($this->supervise)();

    ($this->as)(function () {
        $review = SupervisionReview::query()->sole();
        expect($review->status)->toBe(SupervisionReview::OK)
            ->and($review->verdict)->toBe('grave')
            ->and($review->score)->toBe(3)
            ->and($review->correction_status)->toBe(SupervisionReview::CORRECTION_SENT)
            ->and($review->cost_micros)->toBeGreaterThan(0);

        $feedback = AgentFeedback::query()->sole();
        expect($feedback->agent_id)->toBe($this->flow->agents['recepcao']->id)
            ->and($feedback->from_agent_id)->toBe($this->supervisor->id)
            ->and($feedback->kind)->toBe('bronca')
            ->and($feedback->active)->toBeTrue();

        $correction = Message::query()->whereNull('turn_id')->where('direction', Message::DIRECTION_OUT)->sole();
        expect((string) $correction->content)->toContain('30 dias');
        $delivery = Delivery::query()->where('event', Delivery::EVENT_RESPONSE_READY)->orderByDesc('delivery_seq')->first();
        expect($delivery->payload['origin'])->toBe('supervisao')
            ->and($delivery->payload['messages'][0]['text'])->toContain('30 dias');

        // O que a supervisora recebeu: a conversa, o que a Clara fez e as ferramentas.
        $brief = $this->flow->driver->requests[1]['request'];
        expect($brief->messages[0]->text)->toContain('Clara (`clara`)')->toContain('A instalação leva 5 dias.')
            ->and($brief->system)->toContain('Você é a supervisora.')->toContain('correcao_cliente')
            ->and(array_map(fn ($t) => $t->name, $brief->tools))->toBe(['base_conhecimento']);
    });

    // Próximo turno: a bronca e a correção (no histórico) chegam à Clara.
    $this->flow->driver->push(AgentFlow::out());
    $this->flow->driver->push(review(['avaliacao' => 'ok', 'nota' => 9, 'retornos' => [], 'correcao_cliente' => []]));
    ($this->say)('ok, obrigado');
    $context = $this->flow->driver->requests[2]['request']->messages[0]->text;
    expect($context)->toContain('# Orientações da supervisão')->toContain('Marta (bronca): Você disse 5 dias')
        ->and($context)->toContain('a instalação leva até 30 dias');
});

it('não corrige o cliente quando desligado ou quando a conversa já seguiu, e ignora quem não é supervisionado', function () {
    // Correção desligada.
    ($this->as)(function () {
        $this->supervisor->forceFill(['settings' => [...$this->supervisor->settings, 'corrigir_cliente' => false]])->save();
        app(AgentService::class)->publish($this->supervisor, 'teste');
    });
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['5 dias']]))->push(review());
    ($this->say)('prazo?');
    ($this->supervise)();
    expect(($this->as)(fn () => SupervisionReview::query()->sole()->correction_status))->toBe(SupervisionReview::CORRECTION_DISABLED);

    // A conversa seguiu antes da revisão terminar: não envia.
    ($this->as)(function () {
        $this->supervisor->forceFill(['settings' => [...$this->supervisor->settings, 'corrigir_cliente' => true]])->save();
        app(AgentService::class)->publish($this->supervisor, 'teste');
    });
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['5 dias de novo']]));
    ($this->say)('e o prazo?');
    $late = Queue::pushed(SuperviseTurnJob::class)->first();
    Queue::fake();
    $this->flow->driver->push(AgentFlow::out());
    ($this->say)('alô?');
    $this->flow->driver->push(review());
    app()->call([$late, 'handle']);
    expect(($this->as)(fn () => SupervisionReview::query()->orderByDesc('created_at')->first()->correction_status))->toBe(SupervisionReview::CORRECTION_LATE);

    // Supervisor que não supervisiona a Clara: nem é escolhido.
    ($this->as)(function () {
        $other = app(AgentService::class)->create(['name' => 'Outro', 'prompt' => 'x', 'provider_model_id' => $this->flow->model->id]);
        $this->supervisor->forceFill(['settings' => [...$this->supervisor->settings, 'supervisiona' => [$other->id]]])->save();
        app(AgentService::class)->publish($this->supervisor, 'teste');
        expect(SuperviseTurnJob::supervisorsFor(Execution::query()->orderByDesc('started_at')->first()))->toBe([]);
    });
});

it('a revisão aceita ferramentas e falha registrada quando o formato não vem', function () {
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['5 dias']]));
    $this->flow->driver->push(new ChatResult('', '', [new ToolCall('t1', 'base_conhecimento', ['consulta' => 'prazo de instalação'])], new ChatUsage, ChatResult::STOP_TOOL_USE, 'fake-1'));
    $this->flow->driver->push(review(['avaliacao' => 'ajustar', 'correcao_cliente' => []]));
    ($this->say)('prazo?');
    ($this->supervise)();
    expect(($this->as)(fn () => SupervisionReview::query()->sole()->verdict))->toBe('ajustar')
        ->and($this->flow->driver->requests[2]['request']->messages)->toHaveCount(3); // pedido, chamada, resultado

    $this->flow->driver->push(AgentFlow::out())->push(FakeChatDriver::text('não é json'))->push(FakeChatDriver::text('ainda não'));
    ($this->say)('ok');
    ($this->supervise)();
    $failed = ($this->as)(fn () => SupervisionReview::query()->where('status', SupervisionReview::FAILED)->sole());
    expect($failed->error)->toContain('formato');
});

it('supervisor não entra como nó do fluxo', function () {
    ($this->as)(function () {
        $data = AgentFlow::defaultGraph(['recepcao' => $this->flow->agents['recepcao'], 'marta' => $this->supervisor]);
        $problems = array_column(app(GraphValidator::class)->problems(Graph::fromArray($data)), 'message');
        expect(implode(' ', $problems))->toContain('agente de supervisão');
    });
});

it('painel: cria supervisor, configura quem ele supervisiona, lista revisões e arquiva retornos', function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    app(TenantContext::class)->set($this->tenant);
    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
    $base = '/painel/'.$this->tenant->slug;
    $clara = $this->flow->agents['recepcao'];

    $this->post($base.'/agentes', ['name' => 'Gerente Paulo', 'kind' => 'supervisao', 'avatar_shape' => 'estrela', 'avatar_color' => '#aa3366'])->assertRedirect();
    $paulo = Agent::query()->where('name', 'Gerente Paulo')->sole();
    expect($paulo->kind)->toBe('supervisao')
        ->and(Agent::supervisionSettings($paulo->settings)['supervisiona'])->toBe([$clara->id])
        ->and($paulo->tools)->toBe(['base_conhecimento']);

    $this->patch($base.'/agentes/'.$paulo->id, ['supervision' => ['supervisiona' => [$this->supervisor->id]]])->assertSessionHasErrors('supervision.supervisiona.0');
    $this->patch($base.'/agentes/'.$paulo->id, ['tools' => ['dados_cliente']])->assertSessionHasErrors('tools.0');
    $this->patch($base.'/agentes/'.$paulo->id, ['supervision' => ['supervisiona' => [], 'amostragem' => 30, 'corrigir_cliente' => false]])->assertSessionHasNoErrors();
    expect(Agent::supervisionSettings($paulo->fresh()->settings))->toMatchArray(['nivel' => 'supervisor', 'supervisiona' => [], 'amostragem' => 30, 'corrigir_cliente' => false]);
    $this->patch($base.'/agentes/'.$paulo->id, ['prompt' => 'Você é o gerente.', 'provider_model_id' => $this->flow->model->id])->assertSessionHasNoErrors();
    $this->post($base.'/agentes/'.$paulo->id.'/publicar')->assertSessionHasErrors('supervision');
    $this->patch($base.'/agentes/'.$clara->id, ['supervision' => ['amostragem' => 10]])->assertStatus(422);

    // Uma revisão com bronca para a Clara.
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['5 dias']]))->push(review());
    ($this->say)('prazo?');
    ($this->supervise)();
    app(TenantContext::class)->set($this->tenant);

    $this->get($base.'/supervisao')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Supervision/Index')
        ->has('reviews', 1)
        ->where('reviews.0.verdict', 'grave')
        ->where('reviews.0.supervisor.name', 'Marta')
        ->where('reviews.0.feedbacks.0.agent.name', 'Clara')
        ->where('stats.broncas', 1)
        ->where('stats.corrections', 1));
    $this->get($base.'/supervisao?avaliacao=ok')->assertOk()->assertInertia(fn (Assert $page) => $page->has('reviews', 0));

    $execution = Execution::query()->orderByDesc('started_at')->first();
    $this->get($base.'/execucoes/'.$execution->id)->assertOk()->assertInertia(fn (Assert $page) => $page->has('selected.reviews', 1));
    $this->get($base.'/agentes/'.$clara->id)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('selected.kind', 'atendimento')->has('selected.feedbacks', 1)->where('selected.feedbacks.0.from', 'Marta'));

    $feedback = AgentFeedback::query()->sole();
    $this->post($base.'/agentes/'.$clara->id.'/retornos/'.$feedback->id.'/alternar')->assertRedirect();
    expect($feedback->fresh()->active)->toBeFalse()->and($feedback->fresh()->archived_by)->not->toBeNull();
});

it('supervisora recebe os dados do cliente e o consenso/análise de mídia do turno com impedimento documental', function () {
    // Turno 1: dado comum confirmado pelo cliente fica no estado da conversa.
    $this->flow->driver->push(AgentFlow::out([
        'mensagens' => ['Oi, Ana!'],
        'dados' => [AgentFlow::field('nome_cliente', 'Ana')],
    ]));
    $this->flow->driver->push(review(['avaliacao' => 'ok', 'nota' => 9, 'retornos' => [], 'correcao_cliente' => []]));
    ($this->say)('sou Ana');
    ($this->supervise)();

    // Turno 2: fatura com Desconto Social lido de arquivo do cliente.
    $this->llm->push('midia.classificacao', FakeLlmProvider::classification('fatura_energia', 0.95));
    $this->llm->push('midia.extracao', FakeLlmProvider::extraction([
        'titular_nome' => ['ANA LIMA', 0.95],
        'baixa_renda' => ['Desconto Social', 0.93],
    ]));
    $media = new MediaScenario($this, $this->tenant, $this->key);
    [$message, $attachment] = $media->upload(SyntheticMedia::jpeg(SyntheticMedia::card(['CONTA DE LUZ'])), text: 'segue minha conta');
    $media->analyze($attachment);
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Qualquer oferta']]));
    $this->flow->driver->push(review(['avaliacao' => 'grave', 'nota' => 2, 'resumo' => 'Ofertou mesmo com impedimento documental.']));
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    ($this->supervise)();

    // Pedidos do driver: 0 agente turno1, 1 supervisora turno1, 2 agente turno2, 3 supervisora turno2.
    $brief = $this->flow->driver->requests[3]['request']->messages[0]->text;
    expect($brief)->toContain('# Dados do cliente')
        ->toContain('`nome_cliente`: Ana [confirmado]')
        ->toContain('# Análises de mídia deste turno')
        ->toContain('Consenso da classificação')
        ->toContain('Consenso da extração')
        ->toContain('Impedimentos detectados na fatura: baixa_renda')
        ->toContain('"baixa_renda":{"valor":"Desconto Social"')
        ->toContain('prevalece sobre a negativa do cliente');
});

it('tipo do erro: guarda por agente, ignora o desconhecido e a revisão vale sem a classificação', function () {
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['A instalação leva 5 dias.']]));
    $this->flow->driver->push(review(['erros' => [['agente' => 'clara', 'tipo' => 'inventou'], ['agente' => 'clara', 'tipo' => 'inventou'], ['agente' => 'clara', 'tipo' => 'nada'], ['agente' => 'fantasma', 'tipo' => 'regra']]]));
    ($this->say)('quanto tempo leva?');
    ($this->supervise)();
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Certo.']]));
    $this->flow->driver->push(review(['avaliacao' => 'ok', 'nota' => 9, 'retornos' => [], 'correcao_cliente' => []]));
    ($this->say)('ok');
    ($this->supervise)();

    ($this->as)(function () {
        $id = $this->flow->agents['recepcao']->id;
        [$first, $second] = SupervisionReview::query()->orderBy('created_at')->get()->all();
        expect($first->error_types)->toEqual([['agente' => $id, 'tipo' => 'inventou']])->and($first->deliriumOf($id))->toBe(['inventou'])
            ->and($second->error_types)->toBeNull()->and($second->status)->toBe('ok');
    });
});

it('supervisora é avisada de que falha de leitura não é defeito do arquivo (D-159)', function (array $problems, array $validity, string $expected) {
    $analysis = (new MediaAnalysis)->forceFill(['problems' => $problems, 'validations' => ['fatura' => $validity],
        'fields' => ['titular_nome' => ['valor' => null], 'valor_total' => ['valor' => '213,58']]]);
    $notes = (new ReflectionMethod(Supervisor::class, 'readingNotes'))->invoke(null, $analysis);

    expect(implode(' ', $notes))->toContain($expected);
})->with([
    'parcial' => [['leitura_parcial'], ['valida' => true, 'motivos' => [], 'a_confirmar' => ['titular_nome']], 'pedir outro arquivo, é erro do agente'],
    'incompleta' => [['incompleto'], ['valida' => false, 'motivos' => []], 'Não lidos: titular_nome.'],
]);
