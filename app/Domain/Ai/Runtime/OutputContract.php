<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\Graph;

/**
 * Contrato de saída de um agente no fluxo (docs/AGENTES.md §6): JSON Schema estrito, montado a partir
 * das etapas, dos campos e dos agentes ligados, e o texto que o explica (acrescentado ao prompt).
 */
final class OutputContract
{
    /**
     * @param  list<LoadedAgent>  $transferTargets
     * @param  list<LoadedAgent>  $consultTargets
     * @return array{schema: array<string, mixed>, instructions: string}
     */
    public static function build(Graph $graph, array $transferTargets, array $consultTargets): array
    {
        $actions = [AgentOutput::RESPOND, ...($transferTargets !== [] ? [AgentOutput::TRANSFER] : []), AgentOutput::FINISH];
        $properties = [
            'etapa' => ['type' => 'string', 'enum' => $graph->stageKeys(), 'description' => 'Etapa atual do cliente: uma das chaves da lista, escrita exatamente assim (nunca o número nem o título da etapa).'],
            'motivo_etapa' => ['type' => 'string', 'description' => 'Por que o cliente está nesta etapa, em uma frase.'],
            'acao' => ['type' => 'string', 'enum' => $actions],
            'mensagens' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Mensagens para o cliente, na ordem de envio.'],
            'notas' => ['type' => 'string', 'description' => 'Observações para os outros agentes; não vão ao cliente.'],
            'confianca' => ['type' => 'number', 'description' => 'De 0 a 1.'],
        ];
        if ($transferTargets !== []) {
            $properties['transferir_para'] = ['type' => ['string', 'null'], 'enum' => [...array_map(fn (LoadedAgent $a) => $a->key(), $transferTargets), null]];
            $properties['resumo_para_proximo'] = ['type' => 'string', 'description' => 'Ao passar a vez: o que já sabe e o que espera do próximo agente.'];
        }
        if ($graph->fields() !== []) {
            $properties['dados'] = ['type' => 'array', 'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['campo', 'valor', 'confirmado_pelo_cliente'],
                'properties' => [
                    'campo' => ['type' => 'string', 'enum' => array_column($graph->fields(), 'key')],
                    'valor' => ['type' => 'string'],
                    'confirmado_pelo_cliente' => ['type' => 'boolean'],
                ],
            ]];
        }

        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($properties), 'properties' => $properties];

        $lines = [
            '# Formato da resposta (definido pelo sistema)',
            'Responda sempre com um único objeto JSON, sem texto fora dele, com os campos: '.implode(', ', array_keys($properties)).'.',
            '',
            '## Etapas do cliente (`etapa`, obrigatória: classifique sempre)',
        ];
        foreach ($graph->stages() as $stage) {
            $lines[] = "- `{$stage['key']}`: {$stage['label']}".($stage['description'] !== '' ? " — {$stage['description']}" : '');
        }
        $lines[] = '';
        $lines[] = '## Ações (`acao`)';
        $lines[] = '- `responder`: você conduz; escreva em `mensagens` o que vai para o cliente (curtas, naturais, na ordem de envio).';
        if ($transferTargets !== []) {
            $lines[] = '- `transferir`: passe a vez a outro agente em `transferir_para`, com `resumo_para_proximo`. Deixe `mensagens` vazia; ele responde ao cliente.';
        }
        $lines[] = '- `concluir`: o atendimento terminou; `mensagens` traz a última mensagem ao cliente.';
        if ($transferTargets !== []) {
            $lines[] = '';
            $lines[] = '## Agentes para quem você pode passar a vez';
            foreach ($transferTargets as $target) {
                $lines[] = "- `{$target->key()}`: {$target->name()}".($target->version->role !== '' ? " — {$target->version->role}" : '');
            }
        }
        if ($consultTargets !== []) {
            $lines[] = '';
            $lines[] = '## Agentes que você pode consultar (ferramenta `consultar_agente`; a resposta volta para você)';
            foreach ($consultTargets as $target) {
                $lines[] = "- `{$target->key()}`: {$target->name()}".($target->version->role !== '' ? " — {$target->version->role}" : '');
            }
        }
        if ($graph->fields() !== []) {
            $lines[] = '';
            $lines[] = '## Dados do cliente (`dados`): registre só o que o cliente informou nesta conversa';
            foreach ($graph->fields() as $field) {
                $lines[] = "- `{$field['key']}` ({$field['type']})".($field['description'] !== '' ? ": {$field['description']}" : '')
                    .($field['options'] !== [] ? ' Opções: '.implode(', ', $field['options']).'.' : '');
            }
            $lines[] = 'Marque `confirmado_pelo_cliente` só quando o cliente confirmou o valor explicitamente.';
        }

        return ['schema' => $schema, 'instructions' => implode("\n", $lines)];
    }

    /**
     * Parâmetros da ferramenta de consulta a outro agente.
     *
     * @param  list<LoadedAgent>  $targets
     * @return array<string, mixed>
     */
    public static function consultTool(array $targets): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['agente', 'pergunta'],
            'properties' => [
                'agente' => ['type' => 'string', 'enum' => array_map(fn (LoadedAgent $a) => $a->key(), $targets)],
                'pergunta' => ['type' => 'string', 'description' => 'O que você precisa saber, com o contexto necessário.'],
            ],
        ];
    }
}
