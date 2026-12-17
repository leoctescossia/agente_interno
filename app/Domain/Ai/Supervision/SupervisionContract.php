<?php

namespace App\Domain\Ai\Supervision;

use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;

/** Formato da revisão de um supervisor (acrescentado ao prompt dele na execução, como o contrato dos agentes). */
final class SupervisionContract
{
    public static function instructions(): string
    {
        return <<<'MD'
        # Como entregar a revisão
        Você revisa o trabalho dos agentes de atendimento neste turno. Responda só com o objeto JSON pedido:
        - `avaliacao`: `ok` (atendimento certo), `ajustar` (algo pode melhorar, sem prejuízo ao cliente) ou `grave` (informação errada ou atitude que prejudica o cliente ou a empresa).
        - `nota`: de 0 a 10.
        - `resumo`: uma ou duas frases sobre o turno.
        - `retornos`: o que você diz a cada agente. `tipo` é `bronca` (errou e precisa corrigir a conduta), `sugestao` (como fazer melhor) ou `elogio`. Escreva para o agente, em segunda pessoa, com o que fazer da próxima vez. Broncas e sugestões passam a valer nos próximos atendimentos dele. Lista vazia se não houver nada a dizer.
        - `correcao_cliente`: só quando o cliente recebeu uma informação errada ou incompleta que importa. Mensagens curtas, no tom do atendimento, que corrigem a informação (ex.: "Corrigindo o que eu disse: ..."). Não mencione supervisão nem agentes. Lista vazia se não for preciso corrigir.
        Baseie-se só no que está no material e no que conferir com as ferramentas. Não invente regras da empresa.
        MD;
    }

    /**
     * @param  list<string>  $agentKeys
     * @return array<string, mixed>
     */
    public static function schema(array $agentKeys): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['avaliacao', 'nota', 'resumo', 'retornos', 'correcao_cliente'],
            'properties' => [
                'avaliacao' => ['type' => 'string', 'enum' => SupervisionReview::VERDICTS],
                'nota' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10],
                'resumo' => ['type' => 'string'],
                'retornos' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['agente', 'tipo', 'texto'],
                    'properties' => [
                        'agente' => ['type' => 'string', 'enum' => $agentKeys],
                        'tipo' => ['type' => 'string', 'enum' => AgentFeedback::KINDS],
                        'texto' => ['type' => 'string'],
                    ],
                ]],
                'correcao_cliente' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $agentKeys
     * @return array{avaliacao: string, nota: int, resumo: string, retornos: list<array{agente: string, tipo: string, texto: string}>, correcao_cliente: list<string>}|string
     */
    public static function parse(?array $json, array $agentKeys): array|string
    {
        if ($json === null) {
            return 'A resposta não é um objeto JSON.';
        }
        $verdict = $json['avaliacao'] ?? null;
        if (! in_array($verdict, SupervisionReview::VERDICTS, true)) {
            return '`avaliacao` precisa ser ok, ajustar ou grave.';
        }
        $feedbacks = [];
        foreach (is_array($json['retornos'] ?? null) ? $json['retornos'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $agent = $item['agente'] ?? null;
            $kind = $item['tipo'] ?? null;
            $text = trim((string) ($item['texto'] ?? ''));
            if (! in_array($agent, $agentKeys, true)) {
                return '`retornos[].agente` precisa ser um destes: '.implode(', ', $agentKeys).'.';
            }
            if (! in_array($kind, AgentFeedback::KINDS, true) || $text === '') {
                return '`retornos[]` precisa de `tipo` (bronca, sugestao ou elogio) e `texto`.';
            }
            $feedbacks[] = ['agente' => (string) $agent, 'tipo' => (string) $kind, 'texto' => mb_substr($text, 0, 2000)];
        }
        $correction = array_values(array_filter(array_map(
            fn ($m) => is_string($m) ? mb_substr(trim($m), 0, 4000) : '',
            is_array($json['correcao_cliente'] ?? null) ? $json['correcao_cliente'] : [],
        ), fn (string $m) => $m !== ''));

        return [
            'avaliacao' => (string) $verdict,
            'nota' => max(0, min(10, (int) ($json['nota'] ?? 0))),
            'resumo' => mb_substr(trim((string) ($json['resumo'] ?? '')), 0, 2000),
            'retornos' => $feedbacks,
            'correcao_cliente' => array_slice($correction, 0, 5),
        ];
    }
}
