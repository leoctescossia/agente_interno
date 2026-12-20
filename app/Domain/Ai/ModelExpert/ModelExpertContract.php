<?php

namespace App\Domain\Ai\ModelExpert;

/** Formato da verificação do especialista em modelos (D-161), acrescentado ao prompt dele na execução. */
final class ModelExpertContract
{
    public const VERDICTS = [ModelChecks::OK, ModelChecks::ATTENTION, ModelChecks::SEVERE];

    public static function instructions(bool $canPropose): string
    {
        return implode("\n", [
            '# Como entregar a verificação',
            'Você confere se o modelo de cada agente é bom e compatível com o trabalho dele. Responda só com o objeto JSON pedido:',
            '- `relatorio`: relatório em markdown para a pessoa responsável. Comece pelos agentes com problema grave, depois os que pedem atenção, e termine com o que você propôs e por quê. Seja objetivo.',
            '- `avaliacoes`: uma por agente que você comentar (use a chave dele). `situacao`: `ok`, `atencao` ou `grave`. `comentario`: uma ou duas frases com o motivo.'
                .' Um problema que o sistema marcou como grave continua grave na sua avaliação.',
            $canPropose
                ? '- `propostas`: trocas de modelo. Cada uma só vale depois que uma pessoa aprovar. Preencha `agente`, `modelo` (referência, ex.: `m2`), `contingencia` (referência ou null para manter a atual), `titulo` curto e `motivo` com a evidência e o custo comparado. Lista vazia se nada precisar mudar.'
                : '- `propostas`: você não tem permissão para propor trocas: deixe a lista vazia e escreva as recomendações no relatório.',
            'Use só modelos da lista de habilitados, pela referência. Não proponha um modelo que não aceita as ferramentas do agente.',
        ]);
    }

    /**
     * @param  list<string>  $agentKeys
     * @param  list<string>  $modelRefs
     * @return array<string, mixed>
     */
    public static function schema(array $agentKeys, array $modelRefs): array
    {
        $agents = ['type' => 'string', 'enum' => $agentKeys !== [] ? $agentKeys : ['nenhum']];
        $refs = $modelRefs !== [] ? $modelRefs : ['nenhum'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['relatorio', 'avaliacoes', 'propostas'],
            'properties' => [
                'relatorio' => ['type' => 'string'],
                'avaliacoes' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['agente', 'situacao', 'comentario'],
                    'properties' => ['agente' => $agents, 'situacao' => ['type' => 'string', 'enum' => self::VERDICTS], 'comentario' => ['type' => 'string']],
                ]],
                'propostas' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['agente', 'modelo', 'contingencia', 'titulo', 'motivo'],
                    'properties' => [
                        'agente' => $agents,
                        'modelo' => ['type' => 'string', 'enum' => $refs],
                        'contingencia' => ['type' => ['string', 'null'], 'description' => 'referência do modelo de contingência; null mantém a atual'],
                        'titulo' => ['type' => 'string'],
                        'motivo' => ['type' => 'string'],
                    ],
                ]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $agentKeys
     * @return array{relatorio: string, avaliacoes: array<string, array{situacao: string, comentario: string}>, propostas: list<array<string, mixed>>}|string
     */
    public static function parse(?array $json, array $agentKeys): array|string
    {
        if ($json === null) {
            return 'A resposta não é um objeto JSON.';
        }
        $report = trim((string) ($json['relatorio'] ?? ''));
        if ($report === '') {
            return '`relatorio` não pode ficar vazio.';
        }
        $verdicts = [];
        foreach (is_array($json['avaliacoes'] ?? null) ? $json['avaliacoes'] : [] as $item) {
            if (is_array($item) && in_array($item['agente'] ?? null, $agentKeys, true) && in_array($item['situacao'] ?? null, self::VERDICTS, true)) {
                $verdicts[(string) $item['agente']] = ['situacao' => (string) $item['situacao'], 'comentario' => mb_substr(trim((string) ($item['comentario'] ?? '')), 0, 1000)];
            }
        }
        $proposals = array_values(array_filter(is_array($json['propostas'] ?? null) ? $json['propostas'] : [], 'is_array'));

        return ['relatorio' => mb_substr($report, 0, 30000), 'avaliacoes' => $verdicts, 'propostas' => array_slice($proposals, 0, 10)];
    }
}
