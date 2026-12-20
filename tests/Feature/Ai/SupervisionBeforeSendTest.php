<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionEvent;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Llm\LlmException;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentFlow;

function preReview(array $over = []): ChatResult
{
    $data = ['avaliacao' => 'grave', 'nota' => 4, 'resumo' => 'A Clara trocou o nome do titular.',
        'retornos' => [['agente' => 'clara', 'tipo' => 'bronca', 'texto' => 'Você trocou o nome: a CNH é da Thaiane, não do Matheus.']],
        'correcao_cliente' => ['Leonardo, a CNH enviada está em nome de Thaiane Martins de Lima, e a conta é do Higor. Pode enviar o documento do Higor, frente e verso ou PDF?'], ...$over];

    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 500, output: 80), ChatResult::STOP_END, 'fake-1');
}

beforeEach(function () {
    config(['ane.supervision.before_send' => true]);
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(agents: ['recepcao' => ['name' => 'Clara']]));
    $this->supervisor = ($this->as)(function () {
        $service = app(AgentService::class);
        $agent = $service->create(['name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Supervisora', 'prompt' => 'Você é a supervisora.',
            'provider_model_id' => $this->flow->model->id, 'tools' => [],
            'settings' => ['supervisiona' => [$this->flow->agents['recepcao']->id], 'amostragem' => 100, 'corrigir_cliente' => true]]);
        $service->publish($agent, 'teste');

        return $agent->fresh();
    });
    $this->say = function (string $text) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));
        // O job de depois do envio também roda: não pode revisar de novo nem mandar outra mensagem.
        foreach (Queue::pushed(SuperviseTurnJob::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake();
    };
    $this->replies = fn () => ($this->as)(fn () => Delivery::query()->where('event', Delivery::EVENT_RESPONSE_READY)->orderBy('delivery_seq')->get()
        ->map(fn (Delivery $d) => array_column($d->payload['messages'], 'text'))->all());
});

it('erro na resposta: o cliente recebe uma única resposta, a corrigida, e a do agente fica guardada na revisão', function () {
    $wrong = 'Leonardo, a CNH enviada está em nome de Matheus, mas a conta é do Higor. Pode enviar o documento dele?';
    $this->flow->driver->push(AgentFlow::out(['mensagens' => [$wrong]]))->push(preReview());
    ($this->say)('segue a CNH');

    expect(($this->replies)())->toBe([[preReview()->json()['correcao_cliente'][0]]])
        ->and($this->flow->driver->requests)->toHaveCount(2); // agente + supervisora, sem segunda revisão depois

    ($this->as)(function () use ($wrong) {
        $review = SupervisionReview::query()->sole();
        expect($review->correction_status)->toBe(SupervisionReview::CORRECTION_REPLACED)
            ->and($review->original_reply)->toBe([$wrong])
            ->and(Message::query()->where('direction', Message::DIRECTION_OUT)->pluck('content')->all())->toBe([$review->correction[0]])
            ->and(Execution::query()->sole()->output['mensagens'])->toBe([$review->correction[0]])
            ->and(ExecutionEvent::query()->where('type', 'supervisao.substituiu')->sole()->payload['original'])->toBe([$wrong]);
    });

    // A supervisora soube que a resposta ainda não tinha saído e que a correção vai no lugar dela.
    $request = $this->flow->driver->requests[1]['request'];
    expect($request->messages[0]->text)->toContain('AINDA NÃO ENVIADA): '.$wrong)
        ->and($request->system)->toContain('Revisão antes do envio')
        ->and($request->timeoutS)->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});

it('resposta certa, correção desligada ou supervisora fora do ar: vai a resposta do agente, sem atraso de outra mensagem', function () {
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Tudo certo, Leonardo!']]))
        ->push(preReview(['avaliacao' => 'ok', 'nota' => 10, 'retornos' => [], 'correcao_cliente' => []]));
    ($this->say)('oi');

    ($this->as)(function () {
        $this->supervisor->forceFill(['settings' => [...$this->supervisor->settings, 'corrigir_cliente' => false]])->save();
        app(AgentService::class)->publish($this->supervisor, 'teste');
    });
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['A CNH é do Matheus.']]))->push(preReview());
    ($this->say)('e agora?');

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi!']]))->push(new LlmException('fora do ar', retryable: false));
    ($this->say)('mandei');

    expect(($this->replies)())->toBe([['Tudo certo, Leonardo!'], ['A CNH é do Matheus.'], ['Recebi!']])
        ->and(($this->as)(fn () => SupervisionReview::query()->orderBy('created_at')->get()->map(fn ($r) => [$r->status, $r->correction_status])->all()))
        ->toBe([[SupervisionReview::OK, SupervisionReview::CORRECTION_NONE], [SupervisionReview::OK, SupervisionReview::CORRECTION_DISABLED], [SupervisionReview::FAILED, SupervisionReview::CORRECTION_NONE]]);
});

it('sem tempo no turno: não revisa antes; a revisão de depois do envio não manda segunda mensagem', function () {
    config(['ane.supervision.before_send_budget_s' => 10]);
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['A CNH é do Matheus.']]))->push(preReview());
    ($this->say)('segue');

    expect(($this->replies)())->toBe([['A CNH é do Matheus.']])
        ->and(($this->as)(fn () => SupervisionReview::query()->sole()->correction_status))->toBe(SupervisionReview::CORRECTION_LATE)
        ->and(($this->as)(fn () => ExecutionEvent::query()->where('type', 'supervisao.sem_tempo')->exists()))->toBeTrue();
});

it('o que o fluxo acrescenta (texto fixo, imagem) não é revisado e continua depois da resposta corrigida', function () {
    ($this->as)(function () {
        $graph = AgentFlow::defaultGraph($this->flow->agents);
        $graph['nodes'][] = ['id' => 'extra', 'type' => 'transformar', 'position' => ['x' => 0, 'y' => 0], 'data' => ['atribuicoes' => [
            ['campo' => 'imagem', 'valor' => str_repeat('a', 24).'.jpg'],
            ['campo' => 'mensagem', 'valor' => 'Texto fixo do fluxo.'],
        ]]];
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => $e['id'] !== 'e_recepcao_out'));
        $graph['edges'][] = ['id' => 'x1', 'source' => 'a_recepcao', 'target' => 'extra', 'type' => 'fluxo'];
        $graph['edges'][] = ['id' => 'x2', 'source' => 'extra', 'target' => 'resposta', 'type' => 'fluxo'];
        $workflows = app(WorkflowService::class);
        $workflows->saveDraft($this->flow->workflow, $graph);
        $workflows->publish($this->flow->workflow->fresh(), 'teste');
        $workflows->activate($this->flow->workflow->fresh());
    });
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['A CNH é do Matheus.']]))->push(preReview());
    ($this->say)('segue');

    $payload = ($this->as)(fn () => Delivery::query()->where('event', Delivery::EVENT_RESPONSE_READY)->sole()->payload['messages']);
    expect(array_map(fn ($m) => $m['type'] === 'image' ? 'imagem' : $m['text'], $payload))
        ->toBe([preReview()->json()['correcao_cliente'][0], 'imagem', 'Texto fixo do fluxo.'])
        ->and($this->flow->driver->requests[1]['request']->messages[0]->text)->not->toContain('Texto fixo do fluxo.');
});
