<?php

namespace App\Domain\Ai\Workflows;

/**
 * Grafo de um fluxo (docs/AGENTES.md §3–§5): nós, conexões, etapas do cliente, campos dos dados
 * do cliente e parâmetros. Formato salvo pelo editor (React Flow) e lido pelo motor.
 *
 * Conexões: `fluxo` liga a saída de um nó (`sourceHandle`, padrão `saida`; `erro` para falhas;
 * nas condições, o id da regra ou `senao`) ao próximo nó. Entre agentes, `transferencia` permite
 * passar a vez e `consulta` permite consultar o outro agente como ferramenta.
 *
 * @phpstan-type Node array{id: string, type: string, position: array{x: float|int, y: float|int}, data: array<string, mixed>}
 * @phpstan-type Edge array{id: string, source: string, target: string, sourceHandle: string, type: string}
 * @phpstan-type Stage array{key: string, label: string, description: string, color: string}
 * @phpstan-type Field array{key: string, label: string, type: string, description: string, options: list<string>, pii: bool}
 */
final class Graph
{
    public const NODE_TYPES = ['gatilho', 'agente', 'condicao', 'midia', 'conhecimento', 'transformar', 'validador', 'bitrix', 'resposta'];

    public const EDGE_TYPES = ['fluxo', 'transferencia', 'consulta'];

    public const FIELD_TYPES = ['texto', 'inteiro', 'numero', 'booleano', 'cpf', 'email', 'telefone', 'data', 'opcao'];

    public const OPERATORS = ['igual', 'diferente', 'contem', 'existe', 'nao_existe', 'maior', 'menor', 'parecido'];

    public const OUT = 'saida';

    public const ERROR = 'erro';

    public const ELSE = 'senao';

    /**
     * @param  array<string, Node>  $nodes
     * @param  list<Edge>  $edges
     * @param  list<Stage>  $stages
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        private readonly array $nodes,
        private readonly array $edges,
        private readonly array $stages,
        private readonly array $fields,
        private readonly array $params,
    ) {}

    /**
     * Grafo inicial de um fluxo novo: gatilho → resposta final, com uma etapa.
     *
     * @return array<string, mixed>
     */
    public static function starter(): array
    {
        return [
            'nodes' => [
                ['id' => 'gatilho', 'type' => 'gatilho', 'position' => ['x' => 0, 'y' => 120], 'data' => ['retomar_responsavel' => true]],
                ['id' => 'resposta', 'type' => 'resposta', 'position' => ['x' => 640, 'y' => 120], 'data' => []],
            ],
            'edges' => [],
            'stages' => [['key' => 'inicio', 'label' => 'Início', 'description' => 'Primeiro contato.', 'color' => '#4fbfa8']],
            'fields' => [],
            'params' => [],
        ];
    }

    /**
     * Normaliza o que vier do editor (ignora o que não for reconhecível; quem valida é o GraphValidator).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $nodes = [];
        foreach ((array) ($data['nodes'] ?? []) as $node) {
            if (! is_array($node) || ! is_string($node['id'] ?? null) || ! is_string($node['type'] ?? null)) {
                continue;
            }
            $nodes[$node['id']] = [
                'id' => $node['id'],
                'type' => $node['type'],
                'position' => ['x' => (float) ($node['position']['x'] ?? 0), 'y' => (float) ($node['position']['y'] ?? 0)],
                'data' => is_array($node['data'] ?? null) ? $node['data'] : [],
            ];
        }

        $edges = [];
        foreach ((array) ($data['edges'] ?? []) as $edge) {
            if (! is_array($edge) || ! is_string($edge['source'] ?? null) || ! is_string($edge['target'] ?? null)) {
                continue;
            }
            $type = is_string($edge['type'] ?? null) && in_array($edge['type'], self::EDGE_TYPES, true) ? $edge['type'] : 'fluxo';
            $edges[] = [
                'id' => is_string($edge['id'] ?? null) ? $edge['id'] : $edge['source'].'-'.$edge['target'],
                'source' => $edge['source'],
                'target' => $edge['target'],
                'sourceHandle' => is_string($edge['sourceHandle'] ?? null) && $edge['sourceHandle'] !== '' ? $edge['sourceHandle'] : self::OUT,
                'type' => $type,
            ];
        }

        $stages = [];
        foreach ((array) ($data['stages'] ?? []) as $stage) {
            if (is_array($stage) && is_string($stage['key'] ?? null)) {
                $stages[] = [
                    'key' => $stage['key'],
                    'label' => (string) ($stage['label'] ?? $stage['key']),
                    'description' => (string) ($stage['description'] ?? ''),
                    'color' => (string) ($stage['color'] ?? '#9aa5b1'),
                ];
            }
        }

        $fields = [];
        foreach ((array) ($data['fields'] ?? []) as $field) {
            if (is_array($field) && is_string($field['key'] ?? null)) {
                $fields[] = [
                    'key' => $field['key'],
                    'label' => (string) ($field['label'] ?? $field['key']),
                    'type' => (string) ($field['type'] ?? 'texto'),
                    'description' => (string) ($field['description'] ?? ''),
                    'options' => array_values(array_map('strval', (array) ($field['options'] ?? []))),
                    'pii' => (bool) ($field['pii'] ?? false),
                ];
            }
        }

        return new self($nodes, $edges, $stages, $fields, is_array($data['params'] ?? null) ? $data['params'] : []);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'nodes' => array_values($this->nodes),
            'edges' => $this->edges,
            'stages' => $this->stages,
            'fields' => $this->fields,
            'params' => $this->params,
        ];
    }

    /** @return array<string, Node> */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /** @return Node|null */
    public function node(string $id): ?array
    {
        return $this->nodes[$id] ?? null;
    }

    /** @return list<Node> */
    public function nodesOfType(string $type): array
    {
        return array_values(array_filter($this->nodes, fn (array $n) => $n['type'] === $type));
    }

    /** @return Node|null */
    public function trigger(): ?array
    {
        return $this->nodesOfType('gatilho')[0] ?? null;
    }

    /** @return Node|null nó do agente com este id de agente */
    public function agentNode(string $agentId): ?array
    {
        foreach ($this->nodes as $node) {
            if ($node['type'] === 'agente' && ($node['data']['agent_id'] ?? null) === $agentId) {
                return $node;
            }
        }

        return null;
    }

    /** @return list<string> ids dos agentes usados no grafo */
    public function agentIds(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (array $n) => is_string($n['data']['agent_id'] ?? null) ? $n['data']['agent_id'] : null,
            $this->nodesOfType('agente'),
        ))));
    }

    /** @return list<Edge> */
    public function edges(): array
    {
        return $this->edges;
    }

    /** Próximo nó pela saída `$handle` (conexão de fluxo). */
    public function next(string $nodeId, string $handle = self::OUT): ?string
    {
        foreach ($this->edges as $edge) {
            if ($edge['type'] === 'fluxo' && $edge['source'] === $nodeId && $edge['sourceHandle'] === $handle) {
                return $edge['target'];
            }
        }

        return null;
    }

    /** @return list<string> nós ligados a `$nodeId` por conexões do tipo `$type` (transferencia | consulta) */
    public function linked(string $nodeId, string $type): array
    {
        $out = [];
        foreach ($this->edges as $edge) {
            if ($edge['type'] === $type && $edge['source'] === $nodeId && isset($this->nodes[$edge['target']])) {
                $out[] = $edge['target'];
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<Stage> */
    public function stages(): array
    {
        return $this->stages;
    }

    /** @return list<string> */
    public function stageKeys(): array
    {
        return array_column($this->stages, 'key');
    }

    /** @return Stage|null */
    public function stage(string $key): ?array
    {
        foreach ($this->stages as $stage) {
            if ($stage['key'] === $key) {
                return $stage;
            }
        }

        return null;
    }

    /** @return list<Field> */
    public function fields(): array
    {
        return $this->fields;
    }

    /** @return Field|null */
    public function field(string $key): ?array
    {
        foreach ($this->fields as $field) {
            if ($field['key'] === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Definição do campo no formato do FieldValidator.
     *
     * @return array<string, mixed>
     */
    public function fieldDefinition(string $key): array
    {
        $field = $this->field($key);
        $type = $field['type'] ?? 'texto';

        return match ($type) {
            'inteiro' => ['type' => 'integer'],
            'numero' => ['type' => 'number'],
            'booleano' => ['type' => 'boolean'],
            'cpf', 'email', 'telefone', 'data' => ['type' => 'string', 'x-validador' => $type],
            'opcao' => ['type' => 'string', 'enum' => $field['options'] ?? []],
            default => ['type' => 'string', 'maxLength' => 500],
        };
    }

    /** @return array<string, mixed> */
    public function params(): array
    {
        return $this->params;
    }
}
