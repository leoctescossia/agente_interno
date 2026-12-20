<?php

namespace App\Domain\Ai\Workflows;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Support\Parameters\ParameterSnapshot;
use App\Domain\Webhooks\Models\TeamWebhook;

/** Leitura do fluxo em uso pelo tenant atual. */
final class WorkflowRepository
{
    public function activeVersion(): ?WorkflowVersion
    {
        $workflow = Workflow::query()->where('active', true)->whereNull('archived_at')->first();
        if ($workflow === null || $workflow->published_version_id === null) {
            return null;
        }

        return WorkflowVersion::query()->with('workflow')->find($workflow->published_version_id);
    }

    /** Fluxo que atende uma conversa: o da equipe, se ela veio por webhook (D-157); senão, o ativo. */
    public function versionFor(Conversation $conversation): ?WorkflowVersion
    {
        $webhook = $conversation->api_client_id === null ? null
            : TeamWebhook::query()->with('workflow')->where('api_client_id', $conversation->api_client_id)->first();
        if ($webhook === null) {
            return $this->activeVersion();
        }

        return $webhook->hasUsableWorkflow() ? WorkflowVersion::query()->with('workflow')->find($webhook->workflow?->published_version_id) : null;
    }

    public function parameters(?WorkflowVersion $version): ParameterSnapshot
    {
        return $version !== null ? ParameterSnapshot::with($version->toGraph()->params()) : ParameterSnapshot::defaults();
    }

    /**
     * Configuração por documento do nó Mídia do fluxo ativo (minimização e campos obrigatórios):
     * `{fatura_energia: {campos?, campos_obrigatorios?}, identidade: {campos?, lados_obrigatorios?}}`.
     *
     * @return array<string, mixed>
     */
    public function mediaConfig(?WorkflowVersion $version): array
    {
        foreach ($version?->toGraph()->nodesOfType('midia') ?? [] as $node) {
            if (is_array($node['data']['documentos'] ?? null)) {
                return $node['data']['documentos'];
            }
        }

        return [];
    }

    /**
     * Contexto de um agente no fluxo ativo, para o gerador de prompt (etapas, vizinhos e campos).
     *
     * @return array<string, mixed>
     */
    public function agentContext(Agent $agent): array
    {
        $version = $this->activeVersion();
        if ($version === null) {
            return [];
        }
        $graph = $version->toGraph();
        $neighborhood = self::neighborhood($graph, $agent->id);
        if ($neighborhood === null) {
            return [];
        }
        $names = Agent::query()->whereIn('id', [...$neighborhood['transferencia'], ...$neighborhood['consulta']])->get()->keyBy('id');
        $describe = fn (string $id) => ['nome' => $names->get($id)->name ?? '?', 'papel' => $names->get($id)->role ?? ''];

        return [
            'etapas_do_cliente' => array_map(fn ($s) => ['etapa' => $s['label'], 'descricao' => $s['description']], $graph->stages()),
            'pode_passar_a_vez_para' => array_map($describe, $neighborhood['transferencia']),
            'pode_consultar' => array_map($describe, $neighborhood['consulta']),
            'dados_do_cliente' => array_map(fn ($f) => ['campo' => $f['label'], 'descricao' => $f['description']], $graph->fields()),
        ];
    }

    /**
     * O que um agente "enxerga" do fluxo: etapas, campos e agentes a que está ligado.
     *
     * @return array{etapas: list<string>, campos: list<string>, transferencia: list<string>, consulta: list<string>}|null
     */
    public static function neighborhood(Graph $graph, string $agentId): ?array
    {
        $node = $graph->agentNode($agentId);
        if ($node === null) {
            return null;
        }
        $agentOf = fn (string $nodeId) => (string) ($graph->node($nodeId)['data']['agent_id'] ?? '');

        return [
            'etapas' => array_map(fn ($s) => $s['key'].':'.$s['description'], $graph->stages()),
            'campos' => array_map(fn ($f) => $f['key'].':'.$f['description'], $graph->fields()),
            'transferencia' => array_map($agentOf, $graph->linked($node['id'], 'transferencia')),
            'consulta' => array_map($agentOf, $graph->linked($node['id'], 'consulta')),
        ];
    }
}
