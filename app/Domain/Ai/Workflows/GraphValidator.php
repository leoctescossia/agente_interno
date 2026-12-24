<?php

namespace App\Domain\Ai\Workflows;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Bitrix\DealMapper;
use App\Domain\Media\Vision\CustomDocumentTypes;

/**
 * Problemas que impedem publicar um fluxo. O editor mostra a lista junto do nó afetado.
 */
final class GraphValidator
{
    private const KEY = '/^[a-z][a-z0-9_]{0,59}$/';

    /** @return list<array{node: string|null, message: string}> */
    public function problems(Graph $graph): array
    {
        $problems = [];
        $add = function (?string $node, string $message) use (&$problems): void {
            $problems[] = ['node' => $node, 'message' => $message];
        };
        $nodes = $graph->nodes();

        foreach ($nodes as $node) {
            if (! in_array($node['type'], Graph::NODE_TYPES, true)) {
                $add($node['id'], "Tipo de nó desconhecido: {$node['type']}.");
            }
        }

        // Tipos de documento cadastrados no nó Mídia (D-123).
        foreach ($graph->nodesOfType('midia') as $node) {
            $custom = $node['data']['documentos']['personalizados'] ?? [];
            if (! is_array($custom)) {
                $add($node['id'], 'Documentos personalizados do nó Mídia precisam ser uma lista.');

                continue;
            }
            if (count($custom) > CustomDocumentTypes::MAX_TYPES) {
                $add($node['id'], 'No máximo '.CustomDocumentTypes::MAX_TYPES.' tipos de documento personalizados.');
            }
            $keys = [];
            foreach ($custom as $i => $item) {
                $name = is_array($item) && is_string($item['nome'] ?? null) && $item['nome'] !== '' ? $item['nome'] : 'documento '.((int) $i + 1);
                foreach (is_array($item) ? CustomDocumentTypes::problems($item) : ['formato inválido'] as $problem) {
                    $add($node['id'], "Mídia, $name: $problem.");
                }
                $keys[] = is_array($item) ? ($item['chave'] ?? null) : null;
            }
            foreach (array_unique(array_diff_assoc($keys, array_unique($keys))) as $dup) {
                $add($node['id'], "Mídia: tipo de documento `$dup` repetido.");
            }
        }

        $triggers = $graph->nodesOfType('gatilho');
        if (count($triggers) !== 1) {
            $add(null, 'O fluxo precisa de exatamente um gatilho.');
        } elseif ($graph->next($triggers[0]['id']) === null) {
            $add($triggers[0]['id'], 'Ligue o gatilho ao primeiro nó.');
        }
        if ($graph->nodesOfType('resposta') === []) {
            $add(null, 'Inclua o nó Resposta final: é o único que envia mensagens ao cliente.');
        }

        // Etapas e campos
        if ($graph->stages() === []) {
            $add(null, 'Cadastre ao menos uma etapa do cliente.');
        }
        foreach ([['etapa', array_column($graph->stages(), 'key')], ['campo', array_column($graph->fields(), 'key')]] as [$what, $keys]) {
            foreach ($keys as $key) {
                if (preg_match(self::KEY, $key) !== 1) {
                    $add(null, "Identificador de $what inválido: `$key` (use letras minúsculas, números e _).");
                }
            }
            foreach (array_unique(array_diff_assoc($keys, array_unique($keys))) as $dup) {
                $add(null, "Identificador de $what repetido: `$dup`.");
            }
        }
        foreach ($graph->fields() as $field) {
            if (! in_array($field['type'], Graph::FIELD_TYPES, true)) {
                $add(null, "Tipo inválido no campo `{$field['key']}`.");
            }
            if ($field['type'] === 'opcao' && $field['options'] === []) {
                $add(null, "O campo `{$field['key']}` é de opções e não tem nenhuma.");
            }
        }
        foreach (array_keys($graph->params()) as $param) {
            if (! array_key_exists($param, (array) config('ane.parameters'))) {
                $add(null, "Parâmetro desconhecido: `$param`.");
            }
        }

        // Conexões
        $seen = [];
        foreach ($graph->edges() as $edge) {
            $source = $nodes[$edge['source']] ?? null;
            $target = $nodes[$edge['target']] ?? null;
            if ($source === null || $target === null) {
                $add($edge['source'], 'Conexão com um nó que não existe.');

                continue;
            }
            if ($edge['source'] === $edge['target']) {
                $add($edge['source'], 'Um nó não pode se ligar a ele mesmo.');
            }
            if ($edge['type'] !== 'fluxo' && ($source['type'] !== 'agente' || $target['type'] !== 'agente')) {
                $add($edge['source'], 'Passar a vez e consultar só ligam agentes a agentes.');
            }
            if ($target['type'] === 'gatilho') {
                $add($edge['source'], 'Nada pode apontar para o gatilho.');
            }
            if ($source['type'] === 'resposta' && $edge['type'] === 'fluxo') {
                $add($edge['source'], 'A Resposta final encerra a execução: não tem saída.');
            }
            if ($edge['type'] === 'fluxo') {
                $slot = $edge['source'].'|'.$edge['sourceHandle'];
                if (isset($seen[$slot])) {
                    $add($edge['source'], "A saída `{$edge['sourceHandle']}` está ligada a mais de um nó.");
                }
                $seen[$slot] = true;
            }
        }

        // Nós
        $agentIds = $graph->agentIds();
        $agents = Agent::query()->active()->whereIn('id', $agentIds)->get()->keyBy('id');
        $usedAgents = [];
        foreach ($nodes as $node) {
            $data = $node['data'];
            switch ($node['type']) {
                case 'agente':
                    $agentId = $data['agent_id'] ?? null;
                    $agent = is_string($agentId) ? $agents->get($agentId) : null;
                    if ($agent === null) {
                        $add($node['id'], 'Escolha um agente (ativo) para este nó.');
                    } elseif ($agent->isSupervisor()) {
                        $add($node['id'], "{$agent->name} é um agente de supervisão: ele revisa os atendimentos de fora do fluxo e não entra como nó.");
                    } elseif ($agent->published_version_id === null) {
                        $add($node['id'], "O agente {$agent->name} ainda não foi publicado.");
                    }
                    if (is_string($agentId) && isset($usedAgents[$agentId])) {
                        $add($node['id'], 'O mesmo agente aparece em mais de um nó.');
                    }
                    $usedAgents[(string) $agentId] = true;
                    break;
                case 'condicao':
                    $rules = (array) ($data['regras'] ?? []);
                    if ($rules === []) {
                        $add($node['id'], 'A condição não tem regras.');
                    }
                    foreach ($rules as $rule) {
                        if (! is_array($rule) || ! is_string($rule['id'] ?? null) || ! is_string($rule['campo'] ?? null)
                            || ! in_array($rule['operador'] ?? null, Graph::OPERATORS, true)) {
                            $add($node['id'], 'Regra de condição incompleta.');
                        }
                    }
                    break;
                case 'bitrix':
                    $missing = array_diff(DealMapper::REQUIRED_FIELDS, array_column($graph->fields(), 'key'));
                    if ($missing !== []) {
                        $add($node['id'], 'O envio ao Bitrix24 usa dados que este fluxo não tem: '.implode(', ', $missing).'.');
                    }
                    break;
                case 'transformar':
                    foreach ((array) ($data['atribuicoes'] ?? []) as $set) {
                        $field = is_array($set) ? (string) ($set['campo'] ?? '') : '';
                        $ok = in_array($field, ['etapa', 'nota', 'mensagem'], true)
                            || ($field === 'imagem' && FlowImages::validKey((string) ($set['valor'] ?? '')))
                            || (str_starts_with($field, 'dados.') && $graph->field(substr($field, 6)) !== null);
                        if (! $ok) {
                            $add($node['id'], "Atribuição inválida: `$field`.");
                        }
                    }
                    break;
            }
            if ($node['type'] !== 'resposta' && $node['type'] !== 'gatilho' && ! $this->reachesReply($graph, $node['id'])) {
                $add($node['id'], 'Este nó não chega a uma Resposta final.');
            }
        }

        return $problems;
    }

    /** Segue as saídas de fluxo (e passagens de vez) até achar uma Resposta final. */
    private function reachesReply(Graph $graph, string $start): bool
    {
        $queue = [$start];
        $visited = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            $node = $graph->node($id);
            if ($node === null) {
                continue;
            }
            if ($node['type'] === 'resposta') {
                return true;
            }
            // Agente sem saída ligada: a resposta dele vai direto para a Resposta final (implícita).
            if ($node['type'] === 'agente' && $graph->next($id) === null) {
                return true;
            }
            foreach ($graph->edges() as $edge) {
                if ($edge['source'] === $id && $edge['type'] !== 'consulta') {
                    $queue[] = $edge['target'];
                }
            }
        }

        return false;
    }
}
