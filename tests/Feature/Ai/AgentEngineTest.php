<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionEvent;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\DocumentImpediments;
use App\Domain\Media\MediaPipeline;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Events\ExecutionUpdated;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;
use Tests\Support\FakeLlmProvider as Fake;
use Tests\Support\MediaScenario;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia as S;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = fn (?callable $graph = null, array $agents = ['recepcao' => [], 'especialista' => []]) => ($this->as)(fn () => AgentFlow::make($graph, $agents));
    $n = 0;
    $this->say = function (string $text) use (&$n) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text, 'message_id' => 'm'.(++$n)]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

        return $id;
    };
    $this->execution = fn () => ($this->as)(fn () => Execution::query()->orderByDesc('started_at')->first());
    $this->state = fn () => ($this->as)(fn () => app(StateRepository::class)->load(Conversation::query()->sole()));
    $this->replies = fn () => ($this->as)(fn () => Delivery::query()->where('event', 'response.ready')->orderBy('delivery_seq')->get()
        ->map(fn (Delivery $d) => array_column($d->payload['messages'], 'text'))->all());
});

it('um agente responde, classifica a etapa, registra dados e a execução fica gravada', function () {
    $flow = ($this->flow)();
    $flow->driver->push(AgentFlow::out([
        'etapa' => 'qualificacao', 'motivo_etapa' => 'informou o consumo', 'mensagens' => ['Anotei, Ana!', 'Qual é o seu CPF?'],
        'dados' => [AgentFlow::field('nome_cliente', 'Ana Lima'), AgentFlow::field('consumo_kwh', '420', false)],
        'notas' => 'cliente residencial',
    ], reasoning: 'pensando no consumo'));

    ($this->say)('sou a Ana, gasto uns 420 kWh');

    expect(($this->replies)())->toBe([['Anotei, Ana!', 'Qual é o seu CPF?']]);
    $state = ($this->state)();
    expect($state->etapa())->toBe('qualificacao')
        ->and($state->core['agente_responsavel'])->toBe('recepcao')
        ->and($state->core['notas'][0]['texto'])->toBe('cliente residencial')
        ->and($state->field('nome_cliente')->valor)->toBe('Ana Lima')
        ->and($state->field('nome_cliente')->fonte->value)->toBe('confirmado')
        ->and($state->field('consumo_kwh')->valor)->toBe(420)
        ->and($state->field('consumo_kwh')->fonte->value)->toBe('inferido');

    $execution = ($this->execution)();
    expect($execution->status)->toBe(Execution::OK)
        ->and($execution->etapa)->toBe('qualificacao')
        ->and($execution->final_agent_key)->toBe('recepcao')
        ->and($execution->cost_micros)->toBe(2000) // 1000 × US$1/Mtok + 200 × US$5/Mtok
        ->and(($this->as)(fn () => Conversation::query()->sole()->status))->toBe(ConversationStatus::AguardandoCliente);

    ($this->as)(function () use ($execution) {
        $steps = ExecutionStep::query()->where('execution_id', $execution->id)->orderBy('seq')->get();
        expect($steps->pluck('node_type')->all())->toBe(['agente', 'resposta'])
            ->and($steps[0]->reasoning)->toBe('pensando no consumo')
            ->and($steps[0]->output['acao'])->toBe('responder')
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->pluck('type')->all())
            ->toBe(['execution.started', 'node.started', 'node.finished', 'stage.changed', 'agent.output', 'node.started', 'node.finished', 'execution.finished'])
            ->and(LlmCall::query()->sole()->purpose)->toBe('agente:recepcao')
            ->and(Turn::query()->sole()->workflow_version_id)->not->toBeNull();
    });

    // O prompt é o da versão publicada + o contrato com etapas, passagem de vez e campos.
    $request = $flow->driver->requests[0]['request'];
    expect($request->system)->toStartWith('Você é recepcao.')
        ->toContain('`qualificacao`: Qualificação')
        ->toContain('`especialista`: Especialista')
        ->and($request->outputSchema['properties']['etapa']['enum'])->toBe(['inicio', 'qualificacao', 'proposta'])
        ->and($request->outputSchema['properties']['transferir_para']['enum'])->toBe(['especialista', null])
        ->and($request->messages[0]->text)->toContain('# Mensagens novas do cliente')->toContain('420 kWh');
});

it('passa a vez com resumo: o próximo agente responde e o turno seguinte começa nele', function () {
    $flow = ($this->flow)();
    $flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'especialista', 'mensagens' => [],
        'etapa' => 'qualificacao', 'resumo_para_proximo' => 'Cliente quer proposta para 420 kWh.']));
    $flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Vou montar sua proposta.']]));
    $flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Pronto, enviei!']]));

    ($this->say)('quero uma proposta');
    ($this->say)('e aí?');

    expect(($this->replies)())->toBe([['Vou montar sua proposta.'], ['Pronto, enviei!']]);
    $second = $flow->driver->requests[1]['request'];
    expect($second->system)->toStartWith('Você é especialista.')
        ->and($second->messages[0]->text)->toContain('# Recepcao passou a vez para você')->toContain('Cliente quer proposta para 420 kWh.');
    // Turno 2: retoma direto no responsável (especialista), sem passar pela Recepção.
    expect($flow->driver->requests[2]['request']->system)->toStartWith('Você é especialista.');

    $first = ($this->as)(fn () => Execution::query()->orderBy('started_at')->first());
    expect($first->transfers)->toBe(1)
        ->and(($this->as)(fn () => ExecutionEvent::query()->where('execution_id', $first->id)->where('type', 'agent.transfer')->sole()->payload))
        ->toMatchArray(['from' => 'recepcao', 'to' => 'especialista']);
});

it('saída fora do contrato ganha uma nova tentativa com a explicação do erro', function () {
    $flow = ($this->flow)();
    $flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'financeiro', 'mensagens' => []]));
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Certo!']]));

    ($this->say)('oi');

    expect(($this->replies)())->toBe([['Certo!']]);
    $retry = $flow->driver->requests[1]['request']->messages;
    expect(end($retry)->text)->toContain('`transferir_para` precisa ser um de: especialista');
});

it('saída inválida depois das tentativas: o turno é reagendado (falha recuperável)', function () {
    $flow = ($this->flow)();
    $flow->driver->push(FakeChatDriver::text('não é JSON'))->push(FakeChatDriver::text('ainda não'));

    ($this->say)('oi');

    ($this->as)(function () {
        $turn = Turn::query()->sole();
        expect($turn->status)->toBe(TurnStatus::Collecting)
            ->and($turn->failures)->toBe(1)
            ->and(Execution::query()->sole()->status)->toBe(Execution::FAILED);
    });
    expect(($this->replies)())->toBe([]);
});

it('ciclo de passagens no mesmo turno vira falha visível, sem resposta e sem reprocessar', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['edges'][] = ['id' => 'volta', 'source' => 'a_especialista', 'target' => 'a_recepcao', 'type' => 'transferencia'];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'especialista', 'mensagens' => []]));
    $flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'recepcao', 'mensagens' => []]));
    $flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'especialista', 'mensagens' => []]));

    ($this->say)('oi');

    $execution = ($this->execution)();
    expect($execution->status)->toBe(Execution::FAILED)
        ->and($execution->error)->toContain('de novo no mesmo turno')
        ->and(($this->replies)())->toBe([])
        ->and(($this->as)(fn () => Turn::query()->sole()->status))->toBe(TurnStatus::Committed);
});

it('consulta outro agente como ferramenta e continua com a resposta', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => $e['type'] !== 'transferencia'));
        $graph['edges'][] = ['id' => 'consulta', 'source' => 'a_recepcao', 'target' => 'a_especialista', 'type' => 'consulta'];

        return $graph;
    });
    $flow->driver->push(FakeChatDriver::text('', toolCalls: [new ToolCall('t1', 'consultar_agente', ['agente' => 'especialista', 'pergunta' => 'Qual o prazo de instalação?'])]));
    $flow->driver->push(FakeChatDriver::text('Em média 30 dias.'));
    $flow->driver->push(AgentFlow::out(['mensagens' => ['A instalação leva uns 30 dias.']]));

    ($this->say)('quanto tempo demora?');

    expect(($this->replies)())->toBe([['A instalação leva uns 30 dias.']]);
    $consult = $flow->driver->requests[1]['request'];
    expect($consult->system)->toBe('Você é especialista.')
        ->and($consult->tools)->toBe([])
        ->and($consult->messages[0]->text)->toContain('# Consulta de Recepcao')->toContain('Qual o prazo de instalação?');
    $back = collect($flow->driver->requests[2]['request']->messages)->last();
    expect($back->role)->toBe('tool')->and($back->text)->toContain('Em média 30 dias.');

    ($this->as)(function () {
        $kinds = ExecutionStep::query()->orderBy('seq')->pluck('kind')->all();
        expect($kinds)->toBe(['no', 'consulta', 'no'])
            ->and(ExecutionEvent::query()->where('type', 'agent.mention')->sole()->payload)->toMatchArray(['from' => 'recepcao', 'to' => 'especialista']);
    });
});

it('modelo de contingência do agente assume quando o principal falha', function () {
    $flow = ($this->flow)(agents: ['recepcao' => []]);
    ($this->as)(function () use ($flow) {
        $backup = $flow->model->replicate()->fill(['model' => 'fake-2', 'label' => 'Fake 2']);
        $backup->save();
        $agent = $flow->agents['recepcao'];
        $agent->fill(['fallback_model_id' => $backup->id])->save();
        app(AgentService::class)->publish($agent, 'teste');
    });
    $flow->driver->push(new LlmException('fora do ar', retryable: true, httpStatus: 529));
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Respondi pelo reserva.']]));

    ($this->say)('oi');

    expect(($this->replies)())->toBe([['Respondi pelo reserva.']])
        ->and(array_column($flow->driver->requests, 'model'))->toBe(['fake-1', 'fake-2'])
        ->and(($this->as)(fn () => ExecutionEvent::query()->where('type', 'agent.fallback')->count()))->toBe(1);
});

it('falha de agente segue pela saída de erro até o agente de contingência', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => $e['type'] !== 'transferencia'));
        $graph['edges'][] = ['id' => 'erro', 'source' => 'a_recepcao', 'sourceHandle' => 'erro', 'target' => 'a_especialista', 'type' => 'fluxo'];

        return $graph;
    });
    $flow->driver->push(new LlmException('sem saldo', retryable: false, httpStatus: 402));
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Assumi o atendimento.']]));

    ($this->say)('oi');

    expect(($this->replies)())->toBe([['Assumi o atendimento.']]);
    expect($flow->driver->requests[1]['request']->messages[0]->text)->toContain('# Você foi acionado por uma falha')->toContain('sem saldo');
    ($this->as)(function () {
        expect(ExecutionStep::query()->orderBy('seq')->get()->map(fn ($s) => [$s->kind, $s->status])->all())
            ->toBe([['no', 'erro'], ['contingencia', 'ok'], ['no', 'ok']])
            ->and(ExecutionEvent::query()->where('type', 'node.error_exit')->sole()->payload['reason'])->toBe('agente_falhou')
            ->and(Agent::query()->where('key', 'recepcao')->exists())->toBeTrue();
    });
    expect(($this->execution)()->status)->toBe(Execution::OK);
});

it('condição desvia pelos dados e pela etapa; transformar escreve mensagem fixa', function () {
    $flow = ($this->flow)(function (array $graph, array $agents) {
        $graph['nodes'][] = ['id' => 'cond', 'type' => 'condicao', 'position' => ['x' => 0, 'y' => 0], 'data' => ['regras' => [
            ['id' => 'tem_cpf', 'campo' => 'dados.cpf', 'operador' => 'existe'],
        ]]];
        $graph['nodes'][] = ['id' => 'fixo', 'type' => 'transformar', 'position' => ['x' => 0, 'y' => 0], 'data' => ['atribuicoes' => [
            ['campo' => 'mensagem', 'valor' => 'Já tenho seu CPF, {{dados.nome_cliente}}.'],
            ['campo' => 'etapa', 'valor' => 'proposta'],
        ]]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => $e['id'] !== 'e_start'));
        $graph['edges'][] = ['id' => 'g', 'source' => 'gatilho', 'target' => 'cond', 'type' => 'fluxo'];
        $graph['edges'][] = ['id' => 'c1', 'source' => 'cond', 'sourceHandle' => 'tem_cpf', 'target' => 'fixo', 'type' => 'fluxo'];
        $graph['edges'][] = ['id' => 'c2', 'source' => 'cond', 'sourceHandle' => 'senao', 'target' => 'a_recepcao', 'type' => 'fluxo'];
        $graph['edges'][] = ['id' => 'f', 'source' => 'fixo', 'target' => 'resposta', 'type' => 'fluxo'];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['etapa' => 'qualificacao', 'mensagens' => ['Anotado!'],
        'dados' => [AgentFlow::field('nome_cliente', 'Ana'), AgentFlow::field('cpf', '529.982.247-25')]]));

    ($this->say)('sou Ana, cpf 529.982.247-25');
    ($this->say)('e agora?');

    expect(($this->replies)())->toBe([['Anotado!'], ['Já tenho seu CPF, Ana.']])
        ->and($flow->driver->requests)->toHaveCount(1)
        ->and(($this->state)()->etapa())->toBe('proposta');
});

it('validador pede reescrita ao agente e só libera a resposta corrigida', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['nodes'][] = ['id' => 'val', 'type' => 'validador', 'position' => ['x' => 0, 'y' => 0], 'data' => ['tentativas' => 1]];
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_recepcao_out') {
                $edge['target'] = 'val';
            }
        }
        $graph['edges'][] = ['id' => 'v', 'source' => 'val', 'target' => 'resposta', 'type' => 'fluxo'];

        return $graph;
    }, ['recepcao' => []]);
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Vou consultar no n8n e já volto.']]));
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Vou verificar e já volto.']]));

    ($this->say)('oi');

    expect(($this->replies)())->toBe([['Vou verificar e já volto.']])
        ->and($flow->driver->requests[1]['request']->messages[0]->text)->toContain('O validador recusou suas mensagens')->toContain('n8n');
    ($this->as)(fn () => expect(ExecutionStep::query()->orderBy('seq')->pluck('kind')->all())->toBe(['no', 'no', 'reescrita', 'no', 'no']));
});

it('validador que continua recusando segue pela saída de erro até a resposta padrão', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['nodes'][] = ['id' => 'val', 'type' => 'validador', 'position' => ['x' => 0, 'y' => 0], 'data' => ['tentativas' => 0]];
        $graph['nodes'][] = ['id' => 'padrao', 'type' => 'resposta', 'position' => ['x' => 0, 'y' => 0], 'data' => ['texto_padrao' => 'Um momento, por favor.']];
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_recepcao_out') {
                $edge['target'] = 'val';
            }
        }
        $graph['edges'][] = ['id' => 'v', 'source' => 'val', 'target' => 'resposta', 'type' => 'fluxo'];
        $graph['edges'][] = ['id' => 've', 'source' => 'val', 'sourceHandle' => 'erro', 'target' => 'padrao', 'type' => 'fluxo'];

        return $graph;
    }, ['recepcao' => []]);
    $flow->driver->push(AgentFlow::out(['mensagens' => ['O desconto é garantido pelo chat gpt']]));

    ($this->say)('oi');

    expect(($this->replies)())->toBe([['Um momento, por favor.']]);
});

it('nó Mídia aplica aos dados os campos lidos do documento, com fonte documento', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => ['mapa' => ['nome' => 'nome_cliente']]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi seu documento!']]));

    $media = new MediaScenario($this, $this->tenant, $this->key);
    $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.96, 'rg', 'frente'));
    $this->llm->push('midia.extracao', Fake::extraction(['nome' => ['ANA LIMA', 0.95], 'cpf' => ['529.982.247-25', 0.97]]));
    [$message, $attachment] = $media->upload(S::jpeg(S::card()), text: 'segue meu documento');
    $media->analyze($attachment);
    $id = $message['turn_id'];
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

    $state = ($this->state)();
    expect($state->field('nome_cliente')->valor)->toBe('ANA LIMA')
        ->and($state->field('nome_cliente')->fonte->value)->toBe('documento')
        ->and($state->field('cpf')->valor)->toBe('52998224725')
        ->and($state->field('cpf')->fonte->value)->toBe('documento');
    // Na seção de arquivos os agentes recebem só o resumo (o que foi lido); o valor chega como dado do cliente, com a fonte.
    $input = $flow->driver->requests[0]['request']->messages[0]->text;
    $files = explode('# Conversa até agora', explode('# Arquivos recebidos neste turno', $input)[1])[0];
    expect($files)->toContain('campos_lidos')->toContain('validacoes')->not->toContain('ANA LIMA')->not->toContain('529')
        ->and($input)->toContain('ANA LIMA [documento]');
});

it('fatura em PDF aplica campos numéricos e data ao contexto com fonte documento e resume por arquivo', function () {
    $ref = now()->format('m/Y');
    $due = now()->addDays(5)->format('d/m/Y');
    $dueIso = now()->addDays(5)->toDateString();

    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular da conta', 'type' => 'texto', 'pii' => true];
        $graph['fields'][] = ['key' => 'unidade_consumidora', 'label' => 'Unidade consumidora', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'grupo_subgrupo', 'label' => 'Grupo/subgrupo', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'mes_referencia', 'label' => 'Mês de referência', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'vencimento', 'label' => 'Vencimento', 'type' => 'data'];
        $graph['fields'][] = ['key' => 'valor_total', 'label' => 'Valor total', 'type' => 'numero'];
        $graph['params'] = ['fatura.idade_max_meses' => 3];
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => [
            'documentos' => ['fatura_energia' => ['campos_obrigatorios' => ['titular_nome', 'unidade_consumidora', 'grupo_subgrupo', 'mes_referencia', 'vencimento', 'valor_total']]],
        ]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi sua fatura!']]));

    $media = new MediaScenario($this, $this->tenant, $this->key);
    $pdf = S::textPdf([
        ['CONTA DE ENERGIA - DISTRIBUIDORA FICTICIA', 'Titular: MARIA DE TESTE', 'Unidade consumidora: 123456789', 'Grupo: B - B1'],
        ['Referencia: '.$ref, 'Vencimento: '.$due, 'Valor total: 556,40', 'Consumo: 522 kWh'],
    ]);
    $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.9))
        ->push('midia.classificacao', Fake::classification('fatura_energia', 0.9));
    $this->llm->push('midia.extracao', Fake::extraction([
        'titular_nome' => ['MARIA DE TESTE', 0.95],
        'unidade_consumidora' => ['123456789', 0.95],
        'grupo_subgrupo' => ['B - B1', 0.95],
        'mes_referencia' => [$ref, 0.95],
        'vencimento' => [$due, 0.95],
        'valor_total' => ['556,40', 0.95],
        'consumo_kwh' => ['522', 0.95],
    ]));
    [$message, $attachment] = $media->upload($pdf, 'conta.pdf', 'document');
    $media->analyze($attachment);
    $id = $message['turn_id'];
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

    $state = ($this->state)();
    expect($state->field('titular_nome')->valor)->toBe('MARIA DE TESTE')
        ->and($state->field('titular_nome')->fonte->value)->toBe('documento')
        ->and($state->field('valor_total')->valor)->toBe(556.4)
        ->and($state->field('consumo_kwh')->valor)->toBe(522)
        ->and($state->field('vencimento')->valor)->toBe($dueIso);

    $input = $flow->driver->requests[0]['request']->messages[0]->text;
    expect($input)->toContain('# Dados do cliente')
        ->toContain('MARIA DE TESTE [documento]')
        ->toContain('556.4 [documento]')
        ->toContain($dueIso.' [documento]');
    $files = explode('# Conversa até agora', explode('# Arquivos recebidos neste turno', $input)[1])[0];
    expect(substr_count($files, '"situacao"'))->toBe(1) // página 2 do PDF não vira outro arquivo
        ->and($files)->toContain('"validacoes"')->toContain('"valida":true')->toContain('"idade_fatura"')
        ->and($files)->not->toContain('MARIA DE TESTE')->not->toContain('556');
});

it('falha técnica na leitura do arquivo chega ao agente como erro do sistema, não como arquivo ruim', function () {
    $flow = ($this->flow)();
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Não consegui abrir o arquivo agora, pode enviar de novo?']]));

    $media = new MediaScenario($this, $this->tenant, $this->key);
    [$message, $attachment] = $media->upload(S::jpeg(S::card()), text: 'segue a fatura');
    ($this->as)(fn () => app(MediaPipeline::class)->fail($attachment, new RuntimeException('Provedor respondeu 400')));
    $id = $message['turn_id'];
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

    $input = $flow->driver->requests[0]['request']->messages[0]->text;
    $files = explode('# Conversa até agora', explode('# Arquivos recebidos neste turno', $input)[1])[0];
    expect($files)->toContain('"situacao":"falha_tecnica"')
        ->and($files)->toContain('erro do NOSSO sistema')
        ->and($files)->toContain('enviar o mesmo arquivo de novo')
        ->and($files)->not->toContain('Provedor respondeu'); // detalhe técnico não vai para o agente
});

it('limite de custo por turno interrompe a execução', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['params'] = ['execucao.max_custo_micros' => 1500];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'especialista', 'mensagens' => []]));

    ($this->say)('oi');

    expect(($this->execution)()->status)->toBe(Execution::FAILED)
        ->and(($this->execution)()->error)->toBe('Limite de custo por turno atingido.')
        ->and($flow->driver->requests)->toHaveCount(1);
});

it('sem fluxo ativo o turno falha de forma recuperável', function () {
    ($this->say)('oi');

    ($this->as)(fn () => expect(Turn::query()->sole()->error)->toContain('Nenhum fluxo ativo publicado'));
});

it('transmite a execução ao vivo nos canais privados do tenant e da execução', function () {
    Event::fake([ExecutionUpdated::class]);
    $flow = ($this->flow)(agents: ['recepcao' => []]);
    $flow->driver->push(AgentFlow::out(reasoning: 'raciocínio'));

    ($this->say)('oi');

    Event::assertDispatched(ExecutionUpdated::class, fn (ExecutionUpdated $e) => $e->type === 'thinking.delta' && $e->payload['text'] === 'raciocínio');
    Event::assertDispatched(ExecutionUpdated::class, function (ExecutionUpdated $e) {
        $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

        return $e->type === 'execution.finished' && $channels === ["private-tenant.{$this->tenant->id}.executions", "private-execution.{$e->executionId}"];
    });
});

it('não publica grafo com problemas e marca prompts desatualizados quando a vizinhança muda', function () {
    $flow = ($this->flow)();

    ($this->as)(function () use ($flow) {
        $problems = array_column(app(GraphValidator::class)->problems(Graph::fromArray([
            'nodes' => [['id' => 'a', 'type' => 'agente', 'data' => []]],
            'edges' => [['source' => 'a', 'target' => 'x']],
            'stages' => [['key' => 'Etapa Inválida']],
        ])), 'message');
        expect($problems)->toContain('O fluxo precisa de exatamente um gatilho.')
            ->toContain('Inclua o nó Resposta final: é o único que envia mensagens ao cliente.')
            ->toContain('Escolha um agente (ativo) para este nó.')
            ->toContain('Conexão com um nó que não existe.');

        $service = app(WorkflowService::class);
        $graph = $flow->workflow->graph;
        $graph['nodes'][] = ['id' => 'solto', 'type' => 'condicao', 'data' => []];
        $service->saveDraft($flow->workflow, $graph);
        expect(fn () => $service->publish($flow->workflow, 'teste'))->toThrow(ValidationException::class);

        // Nova etapa muda a vizinhança de todos os agentes com prompt gerado.
        Agent::query()->update(['prompt_outdated' => false]);
        $graph = $flow->workflow->fresh()->graph;
        array_pop($graph['nodes']);
        $graph['stages'][] = ['key' => 'fechamento', 'label' => 'Fechamento', 'description' => 'Contrato assinado'];
        $service->saveDraft($flow->workflow, $graph);
        $version = $service->publish($flow->workflow, 'teste');
        expect($version->version)->toBe(2)
            ->and(Agent::query()->where('prompt_outdated', true)->count())->toBe(2);
    });
});

it('outra conta da família depois de uma inelegível: a fatura válida nova substitui os campos da anterior', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'baixa_renda', 'label' => 'Baixa renda', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular', 'type' => 'texto', 'pii' => true];
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => [
            'documentos' => ['fatura_energia' => ['campos_obrigatorios' => ['titular_nome']]],
        ]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    $media = new MediaScenario($this, $this->tenant, $this->key);
    $send = function (array $fields, string $text, string $card) use ($media) {
        $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
        $this->llm->push('midia.extracao', Fake::extraction($fields));
        [$message, $attachment] = $media->upload(S::jpeg(S::card(['CONTA DE LUZ', $card])), text: $text);
        $media->analyze($attachment);
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    };

    // 1ª conta: baixa renda → a guarda encerra com a mensagem padrão (que oferece outra conta da família).
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Vamos seguir!']]));
    $send(['titular_nome' => ['LEO DA SILVA', 0.95], 'baixa_renda' => ['Desconto Social', 0.93]], 'segue minha conta', 'LEO');
    expect(($this->replies)(0))->toBe([[DocumentImpediments::message(['baixa_renda'], null, 'LEO DA SILVA')]]);

    // 2ª conta, de outra pessoa, sem baixa renda: segue o atendimento normalmente.
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi a conta da Ana, vamos seguir!']]));
    $send(['titular_nome' => ['ANA DA SILVA', 0.95], 'baixa_renda' => [null, 0.0]], 'essa é a da minha mãe', 'ANA');

    $state = ($this->state)();
    expect($state->field('baixa_renda'))->toBeNull()
        ->and($state->field('titular_nome')->valor)->toBe('ANA DA SILVA')
        ->and(($this->replies)())->toBe([
            [DocumentImpediments::message(['baixa_renda'], null, 'LEO DA SILVA')],
            ['Recebi a conta da Ana, vamos seguir!'],
        ]);
});

it('conta nova com o nome não lido: apaga o titular da anterior e manda perguntar, sem pedir outro arquivo (D-159)', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'endereco', 'label' => 'Endereço', 'type' => 'texto', 'pii' => true];
        $graph['fields'][] = ['key' => 'valor_total', 'label' => 'Valor', 'type' => 'numero'];
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular', 'type' => 'texto', 'pii' => true];
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => [
            'documentos' => ['fatura_energia' => ['campos_obrigatorios' => ['titular_nome', 'endereco', 'valor_total']]],
        ]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    $media = new MediaScenario($this, $this->tenant, $this->key);
    $send = function (array $fields, string $text, string $card) use ($media) {
        $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
        $this->llm->push('midia.extracao', Fake::extraction($fields));
        [$message, $attachment] = $media->upload(S::jpeg(S::card(['CONTA DE LUZ', $card])), text: $text);
        $media->analyze($attachment);
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    };

    $flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi a conta!']]));
    $send(['titular_nome' => ['LEO DA SILVA', 0.95], 'endereco' => ['RUA A, 1', 0.95], 'valor_total' => ['300,00', 0.99]], 'segue minha conta', 'LEO');
    expect(($this->state)()->field('titular_nome')->valor)->toBe('LEO DA SILVA');

    $second = ['titular_nome' => ['NOME PALPITE', 0.4], 'endereco' => ['RUA B, 2', 0.5], 'valor_total' => ['213,58', 0.99]];
    $this->llm->push('midia.extracao', Fake::extraction($second));
    $this->llm->push('midia.extracao', Fake::extraction($second));
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Só não consegui ler o nome do titular. Qual é?']]));
    $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
    [$message, $attachment] = $media->upload(S::jpeg(S::card(['CONTA DE LUZ', 'OUTRA'])), text: 'essa é outra');
    $media->analyze($attachment);
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));

    $state = ($this->state)();
    expect($state->field('titular_nome'))->toBeNull()->and($state->field('endereco'))->toBeNull()
        ->and($state->field('valor_total')->valor)->toBe(213.58);
    $input = $flow->driver->requests[1]['request']->messages[0]->text;
    expect($input)->toContain('"situacao":"leitura_parcial"')
        ->toContain('"perguntar_ao_cliente":[{"campo":"titular_nome"},{"campo":"endereco","leitura_incerta":"RUA B, 2"}]')
        ->toContain('não peça outro arquivo')->not->toContain('NOME PALPITE');

    // Cliente respondeu só o nome: o endereço continua cobrado no turno seguinte; com os dois, some.
    $flow->driver->push(AgentFlow::out(['mensagens' => ['E o endereço?'], 'dados' => [AgentFlow::field('titular_nome', 'Ana Lima')]]));
    ($this->say)('Ana Lima');
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Anotado!'], 'dados' => [AgentFlow::field('endereco', 'Rua B, 2')]]));
    ($this->say)('rua B, 2');
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Certo!']]));
    ($this->say)('ok');
    $asked = fn (int $i) => $flow->driver->requests[$i]['request']->messages[0]->text;
    expect($asked(2))->toContain('Falta da fatura já aceita: Titular (`titular_nome`), Endereço (`endereco`)')
        ->and($asked(3))->toContain('Falta da fatura já aceita: Endereço (`endereco`).')
        ->and($asked(4))->not->toContain('Falta da fatura já aceita');
});

it('impedimento de baixa renda lido da fatura prevalece sobre a negativa do cliente e encerra sem oferta', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'baixa_renda', 'label' => 'Baixa renda', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular', 'type' => 'texto', 'pii' => true];
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => [
            'mapa' => ['baixa_renda' => 'baixa_renda', 'titular_nome' => 'titular_nome'],
            'documentos' => ['fatura_energia' => ['campos_obrigatorios' => ['titular_nome']]],
        ]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    // O modelo até tenta seguir/oferecer e confirmar a negativa do cliente; a guarda do backend impede.
    $flow->driver->push(AgentFlow::out([
        'acao' => 'transferir', 'transferir_para' => 'especialista',
        'mensagens' => ['Tem o benefício de Desconto Social ativo. Isso tudo certo?'],
        'dados' => [AgentFlow::field('baixa_renda', 'Não recebo baixa renda')],
    ]));

    $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
    $this->llm->push('midia.extracao', Fake::extraction([
        'titular_nome' => ['LEO DA SILVA', 0.95],
        'baixa_renda' => ['Desconto Social', 0.93],
    ]));
    $media = new MediaScenario($this, $this->tenant, $this->key);
    [$message, $attachment] = $media->upload(S::jpeg(S::card(['CONTA DE LUZ'])), text: 'não recebo baixa renda, pode seguir com a oferta');
    $media->analyze($attachment);
    $id = $message['turn_id'];
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

    $state = ($this->state)();
    expect($state->field('baixa_renda')->valor)->toBe('Desconto Social')
        ->and($state->field('baixa_renda')->fonte->value)->toBe('documento')
        ->and(($this->as)(fn () => Conversation::query()->sole()->status))->toBe(ConversationStatus::Encerrada)
        ->and(($this->replies)(0))->toBe([[DocumentImpediments::message(['baixa_renda'], null, 'LEO DA SILVA')]])
        ->and($flow->driver->requests)->toHaveCount(1); // não houve passagem de vez nem nova oferta

    ($this->as)(function () {
        $execution = Execution::query()->sole();
        expect($execution->transfers)->toBe(0)
            ->and($execution->output['acao'] ?? $execution->final_agent_key)->not->toBeNull()
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->where('type', 'impedimento.dado_recusado')->sole()->payload['campos'])
            ->toBe(['baixa_renda'])
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->where('type', 'impedimento.documental')->sole()->payload)
            ->toMatchArray(['motivos' => ['baixa_renda'], 'acao_original' => 'transferir', 'transferir_para' => 'especialista']);
    });
});

it('impedimento é avisado uma vez: no turno seguinte o agente responde, sem passar a vez nem apagar o impedimento (D-147)', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'baixa_renda', 'label' => 'Baixa renda', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular', 'type' => 'texto', 'pii' => true];
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => [
            'mapa' => ['baixa_renda' => 'baixa_renda', 'titular_nome' => 'titular_nome'],
            'documentos' => ['fatura_energia' => ['campos_obrigatorios' => ['titular_nome']]],
        ]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Vamos seguir!']]));
    $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
    $this->llm->push('midia.extracao', Fake::extraction(['titular_nome' => ['LEO DA SILVA', 0.95], 'baixa_renda' => ['Desconto Social', 0.93]]));
    $media = new MediaScenario($this, $this->tenant, $this->key);
    [$message, $attachment] = $media->upload(S::jpeg(S::card(['CONTA DE LUZ'])), text: 'segue a conta');
    $media->analyze($attachment);
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));

    // O modelo tenta passar a vez e "corrigir" o impedimento; a guarda impede, mas não repete o aviso.
    $flow->driver->push(AgentFlow::out([
        'acao' => 'transferir', 'transferir_para' => 'especialista',
        'mensagens' => ['Entendo, Leo. Se tiver a conta de alguém da família, posso analisar!'],
        'dados' => [AgentFlow::field('baixa_renda', 'não tem')],
    ]));
    ($this->say)('ok, tudo certo');

    $warning = DocumentImpediments::message(['baixa_renda'], null, 'LEO DA SILVA');
    expect(($this->replies)())->toBe([[$warning], ['Entendo, Leo. Se tiver a conta de alguém da família, posso analisar!']])
        ->and(($this->state)()->field('baixa_renda')->valor)->toBe('Desconto Social')
        ->and($flow->driver->requests)->toHaveCount(2)
        ->and($flow->driver->requests[1]['request']->messages[0]->text)
        ->toContain('Conta recusada: a fatura recebida tem Tarifa Social (Baixa Renda) ativa');
    ($this->as)(function () {
        $execution = Execution::query()->orderByDesc('started_at')->first();
        expect($execution->transfers)->toBe(0)
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->where('type', 'impedimento.ja_avisado')->exists())->toBeTrue()
            ->and(ExecutionEvent::query()->where('execution_id', $execution->id)->where('type', 'impedimento.documental')->exists())->toBeFalse();
    });
});

it('fatura com impedimento: a mensagem padrão sai mesmo com o agente sem texto ou fora do formato (D-153)', function (array $outputs, bool $agentFailed) {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'baixa_renda', 'label' => 'Baixa renda', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular', 'type' => 'texto', 'pii' => true];
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => [
            'mapa' => ['baixa_renda' => 'baixa_renda', 'titular_nome' => 'titular_nome'],
            'documentos' => ['fatura_energia' => ['campos_obrigatorios' => ['titular_nome']]],
        ]];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        foreach ($graph['edges'] as &$edge) {
            if ($edge['id'] === 'e_start') {
                $edge['target'] = 'midia';
            }
        }
        $graph['edges'][] = ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'];

        return $graph;
    });
    foreach ($outputs as $output) {
        $flow->driver->push(AgentFlow::out($output));
    }
    $this->llm->push('midia.classificacao', Fake::classification('fatura_energia', 0.95));
    $this->llm->push('midia.extracao', Fake::extraction(['titular_nome' => ['LEO DA SILVA', 0.95], 'baixa_renda' => ['Desconto Social', 0.93]]));
    $media = new MediaScenario($this, $this->tenant, $this->key);
    [$message, $attachment] = $media->upload(S::jpeg(S::card(['CONTA DE LUZ'])));
    $media->analyze($attachment);
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));

    expect(($this->replies)())->toBe([[DocumentImpediments::message(['baixa_renda'], null, 'LEO DA SILVA')]])
        ->and($flow->driver->requests)->toHaveCount(count($outputs))
        ->and($flow->driver->requests[0]['request']->messages[0]->text)->toContain('O cliente ainda NÃO foi avisado')->not->toContain('JÁ foi avisado');
    ($this->as)(fn () => expect(ExecutionEvent::query()->where('type', 'impedimento.sem_agente')->exists())->toBe($agentFailed));
})->with([
    'mensagens vazia' => [[['mensagens' => []]], false],
    'formato errado até o fim' => [[['etapa' => 'inexistente'], ['etapa' => 'inexistente']], true],
]);

it('e-mail na mensagem do cliente é gravado mesmo quando o agente esquece (D-147)', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'email', 'label' => 'E-mail', 'type' => 'email'];

        return $graph;
    });
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi seu e-mail!']]));
    ($this->say)('meu email é Leo.Teste@Exemplo.com.');
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Anotado.'], 'dados' => [AgentFlow::field('email', 'outro@exemplo.com')]]));
    ($this->say)('ou manda pra leo2@exemplo.com');
    $afterAgent = ($this->state)()->field('email')->valor;
    $flow->driver->push(AgentFlow::out(['mensagens' => ['Qual dos dois?']]));
    ($this->say)('a@exemplo.com ou b@exemplo.com');

    expect($afterAgent)->toBe('outro@exemplo.com') // o que o agente informou prevalece
        ->and(($this->state)()->field('email')->valor)->toBe('outro@exemplo.com'); // dois e-mails: ambíguo, não grava
    ($this->as)(fn () => expect(ExecutionEvent::query()->where('type', 'dados.capturado_da_mensagem')->count())->toBe(1));
});

it('fechamento fixo: frente e verso em arquivos separados somam "ambos", nome do documento confere com o titular e a mensagem do fluxo substitui a do agente', function () {
    $flow = ($this->flow)(function (array $graph) {
        $graph['fields'][] = ['key' => 'titular_nome', 'label' => 'Titular', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'documento_nome', 'label' => 'Nome no documento', 'type' => 'texto'];
        $graph['fields'][] = ['key' => 'documento_lado', 'label' => 'Lado', 'type' => 'texto'];
        $graph['nodes'][0]['data']['retomar_responsavel'] = false;
        $graph['nodes'][] = ['id' => 'midia', 'type' => 'midia', 'position' => ['x' => 0, 'y' => 0], 'data' => ['mapa' => ['nome' => 'documento_nome', 'lado' => 'documento_lado']]];
        $graph['nodes'][] = ['id' => 'lado', 'type' => 'condicao', 'position' => ['x' => 0, 'y' => 0], 'data' => ['regras' => [
            ['id' => 'completo', 'campo' => 'dados.documento_lado', 'operador' => 'igual', 'valor' => 'ambos'],
        ]]];
        $graph['nodes'][] = ['id' => 'nome', 'type' => 'condicao', 'position' => ['x' => 0, 'y' => 0], 'data' => ['regras' => [
            ['id' => 'confere', 'campo' => 'dados.documento_nome', 'operador' => 'parecido', 'valor' => '{{dados.titular_nome}}'],
        ]]];
        $graph['nodes'][] = ['id' => 'fecha', 'type' => 'transformar', 'position' => ['x' => 0, 'y' => 0], 'data' => ['substituir_mensagens' => true, 'atribuicoes' => [
            ['campo' => 'mensagem', 'valor' => '{{dados.nome_cliente}}, recebi seu documento! ✅'],
            ['campo' => 'mensagem', 'valor' => 'Perfeito, {{dados.nome_cliente}}! Cadastro concluído.'],
            ['campo' => 'etapa', 'valor' => 'proposta'],
        ]]];
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => ! in_array($e['id'], ['e_start', 'e_recepcao_out'], true)));
        array_push($graph['edges'],
            ['id' => 'g', 'source' => 'gatilho', 'target' => 'midia', 'type' => 'fluxo'],
            ['id' => 'm', 'source' => 'midia', 'target' => 'a_recepcao', 'type' => 'fluxo'],
            ['id' => 'a', 'source' => 'a_recepcao', 'target' => 'lado', 'type' => 'fluxo'],
            ['id' => 'l1', 'source' => 'lado', 'sourceHandle' => 'completo', 'target' => 'nome', 'type' => 'fluxo'],
            ['id' => 'l2', 'source' => 'lado', 'sourceHandle' => 'senao', 'target' => 'resposta', 'type' => 'fluxo'],
            ['id' => 'n1', 'source' => 'nome', 'sourceHandle' => 'confere', 'target' => 'fecha', 'type' => 'fluxo'],
            ['id' => 'n2', 'source' => 'nome', 'sourceHandle' => 'senao', 'target' => 'resposta', 'type' => 'fluxo'],
            ['id' => 'f', 'source' => 'fecha', 'target' => 'resposta', 'type' => 'fluxo'],
        );

        return $graph;
    });
    $media = new MediaScenario($this, $this->tenant, $this->key);
    $send = function (string $side, string $reply, array $dados = []) use ($flow, $media) {
        $flow->driver->push(AgentFlow::out(['mensagens' => [$reply], 'dados' => $dados]));
        $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.96, 'cnh', $side));
        $this->llm->push('midia.extracao', Fake::extraction(['nome' => ['WILLIAM DE SOUZA LOPES', 0.95], 'lado' => [$side, 0.95]]));
        [$message, $attachment] = $media->upload(S::jpeg(S::card(["CNH $side"])), text: "documento ($side)");
        $media->analyze($attachment);
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    };

    $send('frente', 'Recebi a frente. Pode mandar o verso?', [AgentFlow::field('nome_cliente', 'Leonardo'), AgentFlow::field('titular_nome', 'WILLIAM LOPES')]);
    $send('verso', 'Estou finalizando seu cadastro!');

    expect(($this->replies)())->toBe([['Recebi a frente. Pode mandar o verso?'], ['Leonardo, recebi seu documento! ✅', 'Perfeito, Leonardo! Cadastro concluído.']])
        ->and(($this->state)()->field('documento_lado')->valor)->toBe('ambos')
        ->and(($this->state)()->etapa())->toBe('proposta');
});

it('imagem do fluxo: o admin sobe a imagem, o Transformar a envia depois da resposta do agente e o integrador recebe type image com URL assinada', function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    app(TenantContext::class)->set($this->tenant);
    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
    $path = tempnam(sys_get_temp_dir(), 'img');
    file_put_contents($path, S::jpeg(S::card(['EXEMPLO DE FATURA'])));
    $file = new UploadedFile($path, 'exemplo.jpg', 'image/jpeg', null, true);
    $base = '/painel/'.$this->tenant->slug;
    $this->post("$base/fluxos/imagens", ['imagem' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
    $key = $this->post("$base/fluxos/imagens", ['imagem' => $file], ['Accept' => 'application/json'])->assertOk()->json('key');
    expect(FlowImages::validKey($key))->toBeTrue();

    $flow = ($this->flow)(function (array $graph) use ($key) {
        $graph['nodes'][] = ['id' => 'pede', 'type' => 'condicao', 'position' => ['x' => 0, 'y' => 0], 'data' => ['regras' => [
            ['id' => 'fatura', 'campo' => 'etapa', 'operador' => 'igual', 'valor' => 'proposta'],
        ]]];
        $graph['nodes'][] = ['id' => 'exemplo', 'type' => 'transformar', 'position' => ['x' => 0, 'y' => 0], 'data' => ['atribuicoes' => [
            ['campo' => 'imagem', 'valor' => $key],
            ['campo' => 'mensagem', 'valor' => '⬆️ Enviei uma imagem de exemplo.'],
        ]]];
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => $e['id'] !== 'e_recepcao_out'));
        array_push($graph['edges'],
            ['id' => 'a', 'source' => 'a_recepcao', 'target' => 'pede', 'type' => 'fluxo'],
            ['id' => 'p1', 'source' => 'pede', 'sourceHandle' => 'fatura', 'target' => 'exemplo', 'type' => 'fluxo'],
            ['id' => 'p2', 'source' => 'pede', 'sourceHandle' => 'senao', 'target' => 'resposta', 'type' => 'fluxo'],
            ['id' => 'x', 'source' => 'exemplo', 'target' => 'resposta', 'type' => 'fluxo'],
        );

        return $graph;
    });
    // Três mensagens do agente + imagem + texto: o limite (3) junta só textos; a imagem fica separada.
    $flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Um', 'Dois', 'Pode me enviar a fatura?']]));
    ($this->say)('quero');

    $messages = ($this->as)(fn () => Delivery::query()->where('event', 'response.ready')->sole()->payload['messages']);
    expect(array_column($messages, 'type'))->toBe(['text', 'text', 'text', 'image'])
        ->and($messages[2]['text'])->toBe("Pode me enviar a fatura?\n\n⬆️ Enviei uma imagem de exemplo.")
        ->and($messages[3]['mime'])->toBe('image/jpeg');
    // O integrador baixa sem sessão; sem assinatura, não.
    auth()->logout();
    $url = $messages[3]['image_url'];
    expect($this->get($url)->assertOk()->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($this->get(explode('?', $url)[0])->status())->toBe(403);
    // No histórico do agente, a imagem vira descrição.
    $flow->driver->push(AgentFlow::out());
    ($this->say)('ok');
    expect($flow->driver->requests[1]['request']->messages[0]->text)->toContain('[imagem de exemplo enviada pelo fluxo]')->not->toContain('[[imagem:');
});

it('cliente que volta depois de semanas: o agente recebe a data da última conversa, a pausa marcada no histórico e a etapa salva', function () {
    $flow = ($this->flow)();
    $flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Pode me mandar a fatura?']]));
    ($this->say)('quero o desconto');
    $this->travel(40)->days();
    $flow->driver->push(AgentFlow::out(['etapa' => 'proposta']));
    ($this->say)('oi, voltei');

    $first = $flow->driver->requests[0]['request']->messages[0]->text;
    $context = $flow->driver->requests[1]['request']->messages[0]->text;
    expect($first)->not->toContain('O cliente está voltando')
        ->and($context)->toContain('(há 40 dias). O cliente está voltando')
        ->toContain('- Etapa atual do cliente: Proposta')
        ->toContain("Você (atendimento): Pode me mandar a fatura?\n")
        ->not->toContain('(… 40 dias depois');
});
