<?php

namespace Tests\Support;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Ai\Workflows\WorkflowService;

/**
 * Plataforma de agentes pronta para os testes (roda dentro do contexto de um tenant): provedor falso,
 * modelo, agentes publicados e um fluxo ativo. Padrão: gatilho (retoma o responsável) → Recepção, que
 * pode passar a vez para Especialista; as duas saídas vão para a Resposta final.
 */
final class AgentFlow
{
    /** @var array<string, Agent> por chave */
    public array $agents = [];

    public Workflow $workflow;

    public WorkflowVersion $version;

    private function __construct(public readonly FakeChatDriver $driver, public readonly ProviderModel $model) {}

    /**
     * @param  callable(array<string, mixed>, array<string, Agent>): array<string, mixed>|null  $graph  ajusta o grafo padrão
     * @param  array<string, array<string, mixed>>  $agents  chave → atributos extras
     */
    public static function make(?callable $graph = null, array $agents = ['recepcao' => [], 'especialista' => []], array $modelCaps = ['tools' => true, 'structured_output' => true, 'reasoning' => true, 'effort' => true]): self
    {
        $driver = new FakeChatDriver;
        app(DriverRegistry::class)->fake(ProviderType::Anthropic, $driver);
        $connection = ProviderConnection::create(['name' => 'Fake', 'type' => ProviderType::Anthropic, 'api_key' => 'sk-teste-123456']);
        $model = ProviderModel::create(['connection_id' => $connection->id, 'model' => 'fake-1', 'label' => 'Fake 1', 'enabled' => true,
            'capabilities' => $modelCaps, 'input_per_mtok_micros' => 1_000_000, 'output_per_mtok_micros' => 5_000_000]);

        $flow = new self($driver, $model);
        $service = app(AgentService::class);
        foreach ($agents as $key => $attributes) {
            $agent = $service->create([
                'name' => ucfirst($key),
                'role' => "Papel de $key",
                'instructions' => "Instruções de $key",
                'prompt' => "Você é $key.",
                'provider_model_id' => $model->id,
                ...$attributes,
            ]);
            $service->publish($agent, 'teste');
            $flow->agents[$key] = $agent->fresh() ?? $agent;
        }

        $data = self::defaultGraph($flow->agents);
        if ($graph !== null) {
            $data = $graph($data, $flow->agents);
        }

        $workflows = app(WorkflowService::class);
        $flow->workflow = $workflows->create('Atendimento');
        $workflows->saveDraft($flow->workflow, $data);
        $flow->version = $workflows->publish($flow->workflow, 'teste');
        $workflows->activate($flow->workflow);

        return $flow;
    }

    /**
     * @param  array<string, Agent>  $agents
     * @return array<string, mixed>
     */
    public static function defaultGraph(array $agents): array
    {
        $nodes = [
            ['id' => 'gatilho', 'type' => 'gatilho', 'position' => ['x' => 0, 'y' => 0], 'data' => ['retomar_responsavel' => true]],
            ['id' => 'resposta', 'type' => 'resposta', 'position' => ['x' => 900, 'y' => 0], 'data' => []],
        ];
        $edges = [];
        $first = null;
        $row = 0;
        foreach ($agents as $key => $agent) {
            $nodes[] = ['id' => "a_$key", 'type' => 'agente', 'position' => ['x' => 320, 'y' => ($row++) * 220 - 110], 'data' => ['agent_id' => $agent->id]];
            $edges[] = ['id' => "e_{$key}_out", 'source' => "a_$key", 'target' => 'resposta', 'type' => 'fluxo'];
            $first ??= $key;
        }
        if ($first !== null) {
            $edges[] = ['id' => 'e_start', 'source' => 'gatilho', 'target' => "a_$first", 'type' => 'fluxo'];
        }
        if (isset($agents['recepcao'], $agents['especialista'])) {
            $edges[] = ['id' => 'e_transfer', 'source' => 'a_recepcao', 'target' => 'a_especialista', 'type' => 'transferencia'];
        }

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'stages' => [
                ['key' => 'inicio', 'label' => 'Início', 'description' => 'Primeiro contato'],
                ['key' => 'qualificacao', 'label' => 'Qualificação', 'description' => 'Entendendo a necessidade'],
                ['key' => 'proposta', 'label' => 'Proposta', 'description' => 'Proposta apresentada'],
            ],
            'fields' => [
                ['key' => 'nome_cliente', 'label' => 'Nome', 'type' => 'texto', 'pii' => true],
                ['key' => 'cpf', 'label' => 'CPF', 'type' => 'cpf', 'pii' => true],
                ['key' => 'consumo_kwh', 'label' => 'Consumo médio (kWh)', 'type' => 'inteiro'],
            ],
            'params' => [],
        ];
    }

    /**
     * Saída de agente no contrato (JSON), como o modelo devolveria.
     *
     * @param  array<string, mixed>  $over
     */
    public static function out(array $over = [], string $reasoning = '', int $input = 1000, int $output = 200): ChatResult
    {
        $data = [
            'etapa' => 'inicio',
            'motivo_etapa' => 'primeiro contato',
            'acao' => 'responder',
            'transferir_para' => null,
            'resumo_para_proximo' => '',
            'mensagens' => ['Olá! Como posso ajudar?'],
            'dados' => [],
            'notas' => '',
            'confianca' => 0.9,
            ...$over,
        ];

        return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), $reasoning, [], new ChatUsage(input: $input, output: $output),
            ChatResult::STOP_END, 'fake-1', 'req');
    }

    /** @return array<string, mixed> dado no formato da saída */
    public static function field(string $campo, string $valor, bool $confirmado = true): array
    {
        return ['campo' => $campo, 'valor' => $valor, 'confirmado_pelo_cliente' => $confirmado];
    }
}
