<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowService;

/**
 * Ferramentas de um gerente com a permissão `editar_fluxos` (D-124): ler qualquer fluxo e criar ou
 * editar o rascunho dos fluxos DELE. Fluxo ativo e fluxos das pessoas ficam só para leitura: para
 * mudar o fluxo ativo, o gerente copia, edita a cópia e propõe ativá-la (uma pessoa aprova).
 */
final class ManagerFlowTools
{
    public const MAX_FLOWS_PER_MANAGER = 5;

    public function __construct(private readonly WorkflowService $workflows, private readonly GraphValidator $validator) {}

    /** @return array<string, mixed> */
    public function view(Agent $manager, ?string $id): array
    {
        $list = Workflow::query()->whereNull('archived_at')->orderByDesc('active')->orderBy('name')->get();
        $out = ['fluxos' => $list->map(fn (Workflow $w) => ['id' => $w->id, 'nome' => $w->name, 'ativo' => $w->active,
            'seu' => $w->managed_by_agent_id === $manager->id, 'publicado' => $w->published_version_id !== null])->values()->all()];
        $flow = $id !== null && $id !== '' ? $list->firstWhere('id', $id) : $list->firstWhere('active', true);
        if ($flow === null) {
            return [...$out, 'erro' => 'Fluxo não encontrado. Use um id da lista.'];
        }

        return [...$out, 'fluxo' => ['id' => $flow->id, 'nome' => $flow->name, 'ativo' => $flow->active, 'seu' => $flow->managed_by_agent_id === $manager->id,
            'grafo' => $flow->graph, 'problemas' => array_column($this->validator->problems(Graph::fromArray($flow->graph)), 'message')]];
    }

    /**
     * Cria (sem `fluxo_id`) ou substitui o rascunho de um fluxo do gerente. Devolve os problemas que
     * impediriam a publicação, para ele corrigir.
     *
     * @return array<string, mixed>
     */
    public function save(Agent $manager, ?string $id, string $name, string $graphJson): array
    {
        $graph = json_decode($graphJson, true);
        if (! is_array($graph)) {
            return ['erro' => '`grafo` precisa ser o JSON do fluxo (nodes, edges, stages, fields, params).'];
        }
        $name = mb_substr(trim($name), 0, 120);
        if ($id === null || $id === '') {
            if (Workflow::query()->whereNull('archived_at')->where('managed_by_agent_id', $manager->id)->count() >= self::MAX_FLOWS_PER_MANAGER) {
                return ['erro' => 'Você já tem '.self::MAX_FLOWS_PER_MANAGER.' fluxos. Edite um deles em vez de criar outro.'];
            }
            $flow = $this->workflows->create($name !== '' ? $name : 'Fluxo de '.$manager->name, "Criado por {$manager->name} (gerente).");
            $flow->forceFill(['managed_by_agent_id' => $manager->id])->save();
        } else {
            $flow = Workflow::query()->whereNull('archived_at')->find($id);
            if ($flow === null) {
                return ['erro' => 'Fluxo não encontrado.'];
            }
            if ($flow->managed_by_agent_id !== $manager->id || $flow->active) {
                return ['erro' => 'Você só edita os seus fluxos que não estão ativos. Para mudar este, salve uma cópia (sem fluxo_id) e proponha ativá-la.'];
            }
            if ($name !== '') {
                $flow->name = $name;
            }
        }
        $this->workflows->saveDraft($flow, self::layout($graph));
        $problems = array_column($this->validator->problems(Graph::fromArray($flow->graph)), 'message');

        return ['fluxo_id' => $flow->id, 'nome' => $flow->name, 'salvo' => true, 'problemas' => $problems,
            'proximo_passo' => $problems === [] ? 'Sem problemas: proponha `ativar_fluxo` com este fluxo_id se ele deve atender os clientes.' : 'Corrija os problemas e salve de novo.'];
    }

    /**
     * Posições para os nós sem posição (o editor desenha onde estiver): colunas pela distância ao gatilho.
     *
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    public static function layout(array $graph): array
    {
        $nodes = array_values(array_filter((array) ($graph['nodes'] ?? []), 'is_array'));
        $placed = array_filter($nodes, fn (array $n) => isset($n['position']['x'], $n['position']['y']) && ($n['position']['x'] != 0 || $n['position']['y'] != 0));
        if (count($placed) === count($nodes)) {
            return $graph;
        }
        $depth = [];
        $start = array_values(array_filter($nodes, fn (array $n) => ($n['type'] ?? null) === 'gatilho'))[0]['id'] ?? null;
        $queue = $start !== null ? [[$start, 0]] : [];
        while ($queue !== []) {
            [$id, $d] = array_shift($queue);
            if (isset($depth[$id])) {
                continue;
            }
            $depth[$id] = $d;
            foreach ((array) ($graph['edges'] ?? []) as $edge) {
                if (is_array($edge) && ($edge['source'] ?? null) === $id && is_string($edge['target'] ?? null)) {
                    $queue[] = [$edge['target'], $d + 1];
                }
            }
        }
        $rows = [];
        foreach ($nodes as $i => $node) {
            if (in_array($node, $placed, true)) {
                continue;
            }
            $column = $depth[$node['id'] ?? ''] ?? (max([0, ...array_values($depth)]) + 1);
            $row = $rows[$column] = ($rows[$column] ?? -1) + 1;
            $nodes[$i]['position'] = ['x' => $column * 300, 'y' => $row * 160];
        }

        return [...$graph, 'nodes' => $nodes];
    }
}
