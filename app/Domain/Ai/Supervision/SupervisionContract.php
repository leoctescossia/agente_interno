<?php

namespace App\Domain\Ai\Supervision;

use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;

/** Formato da revisão de um supervisor (acrescentado ao prompt dele na execução, como o contrato dos agentes). */
final class SupervisionContract
{
    public static function instructions(bool $canEdit = false, bool $beforeSend = false): string
    {
        return self::base().($beforeSend ? "\n\n".self::beforeSend() : '').($canEdit ? "\n\n".self::editing() : '');
    }

    /** D-139: a resposta ainda não foi enviada; a correção vai no lugar dela, numa resposta só. */
    private static function beforeSend(): string
    {
        return <<<'MD'
        # Revisão antes do envio
        A resposta do agente neste turno AINDA NÃO FOI ENVIADA ao cliente: você a revisa antes. Por isso, `correcao_cliente` aqui é a resposta que vai NO LUGAR da do agente:
        - Escreva a resposta completa e final (no máximo 2 mensagens), no mesmo tom, seguindo os mesmos modelos e o mesmo próximo passo, só com o erro corrigido. Mantenha o que estava certo.
        - Não escreva "corrigindo", não mencione erro, revisão, supervisão ou agentes: para o cliente é a primeira e única resposta.
        - Se a resposta do agente estiver certa, deixe `correcao_cliente` vazia: ela será enviada como está.
        - Troque a resposta só por erro de fato (informação errada, dado ou nome trocado, pedido indevido ou fora de ordem, regra descumprida). Estilo e preferência pessoal não justificam trocar: vão como sugestão.
        MD;
    }

    private static function base(): string
    {
        return <<<'MD'
        # Como entregar a revisão
        Você revisa o trabalho dos agentes de atendimento neste turno. Responda só com o objeto JSON pedido:
        - `avaliacao`: `ok` (atendimento certo), `ajustar` (algo pode melhorar, sem prejuízo ao cliente) ou `grave` (informação errada ou atitude que prejudica o cliente ou a empresa).
        - `nota`: de 0 a 10.
        - `resumo`: uma ou duas frases sobre o turno.
        - `retornos`: o que você diz a cada agente. `tipo` é `bronca` (errou e precisa corrigir a conduta), `sugestao` (como fazer melhor) ou `elogio`. Escreva para o agente, em segunda pessoa, com o que fazer da próxima vez. Broncas e sugestões passam a valer nos próximos atendimentos dele. Lista vazia se não houver nada a dizer.
        - `erros`: o tipo de cada erro deste turno, por agente. Lista vazia se a avaliação for `ok`. Não repita o mesmo tipo para o mesmo agente. Tipos:
          - `inventou`: afirmou algo que o material, a base ou as instruções não confirmam, ou que contradizem.
          - `insistiu`: repetiu ao cliente a mesma resposta ou pergunta errada, mesmo depois de ele contestar ou esclarecer. Falha repetida de etapa, motivo ou registro interno não é `insistiu`: é `regra`.
          - `ignorou_cliente`: ignorou, trocou ou pediu de novo algo que o cliente já informou.
          - `regra`: descumpriu uma regra, a etapa ou a ordem do atendimento, sem inventar informação.
          - `forma`: tom, tamanho ou formato.
        - `correcao_cliente`: só quando o cliente recebeu uma informação errada ou incompleta que importa. Mensagens curtas, no tom do atendimento, que corrigem a informação (ex.: "Corrigindo o que eu disse: ..."). Não mencione supervisão nem agentes. Lista vazia se não for preciso corrigir.
        Baseie-se só no que está no material e no que conferir com as ferramentas. Não invente regras da empresa.
        MD;
    }

    /** Ajuste no prompt do atendente (D-138): só para erro repetido, troca cirúrgica, conferida pelo sistema. */
    private static function editing(): string
    {
        return <<<'MD'
        # Ajuste no prompt do atendente (use com parcimônia)
        Você pode corrigir o prompt do atendente quando um erro se REPETE. Cada retorno tem também `repete`, `trecho_atual` e `trecho_novo`:
        - `repete`: a referência (ex.: `r2`) de um retorno seu que ainda vale, de OUTRA conversa, sobre o MESMO problema deste turno. null se não for repetição.
        - `trecho_atual` e `trecho_novo`: só quando `repete` não é null e o erro vem de uma regra do prompt que falta, está ambígua ou está errada. `trecho_atual` é copiado LITERALMENTE do prompt atual (uma frase ou um parágrafo, de 15 a 1500 caracteres, que apareça uma única vez). `trecho_novo` é o mesmo trecho reescrito com a correção, mantendo o estilo e o resto do texto. Para acrescentar uma regra, copie a frase vizinha e devolva-a com a regra nova ao lado. Senão, os dois null.
        Regras para o ajuste:
        1. No máximo um ajuste por revisão, e só para o problema que se repetiu. Erro de um caso isolado vira só retorno.
        2. Troque o mínimo necessário. Não reescreva seções, não reorganize, não mude o tom, não resuma nem tire regras que não têm relação com o erro.
        3. Nunca contrarie as instruções que o agente recebeu, os fatos da base de conhecimento ou um trecho entre [FIXO] e [/FIXO] (esses só uma pessoa altera).
        4. Só regras confirmadas no material ou na base. Na dúvida, não ajuste: deixe só o retorno.
        5. Se o erro é do agente desobedecer uma regra que já está clara no prompt, não ajuste: dê a bronca.
        O sistema confere tudo isso. Se o ajuste não passar, fica valendo só o retorno.
        MD;
    }

    /**
     * @param  list<string>  $agentKeys
     * @return array<string, mixed>
     */
    public static function schema(array $agentKeys, bool $canEdit = false): array
    {
        $item = [
            'agente' => ['type' => 'string', 'enum' => $agentKeys],
            'tipo' => ['type' => 'string', 'enum' => AgentFeedback::KINDS],
            'texto' => ['type' => 'string'],
        ];
        if ($canEdit) {
            $item += [
                'repete' => ['type' => ['string', 'null'], 'description' => 'referência (r1, r2…) do retorno anterior, de outra conversa, sobre o mesmo erro'],
                'trecho_atual' => ['type' => ['string', 'null'], 'description' => 'trecho copiado literalmente do prompt do agente'],
                'trecho_novo' => ['type' => ['string', 'null'], 'description' => 'o mesmo trecho com a correção'],
            ];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['avaliacao', 'nota', 'resumo', 'erros', 'retornos', 'correcao_cliente'],
            'properties' => [
                'avaliacao' => ['type' => 'string', 'enum' => SupervisionReview::VERDICTS],
                'nota' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10],
                'resumo' => ['type' => 'string'],
                'erros' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['agente', 'tipo'],
                    'properties' => ['agente' => ['type' => 'string', 'enum' => $agentKeys], 'tipo' => ['type' => 'string', 'enum' => array_keys(SupervisionReview::ERROR_TYPES)]],
                ]],
                'retornos' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => array_keys($item), 'properties' => $item,
                ]],
                'correcao_cliente' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $agentKeys
     * @return array{avaliacao: string, nota: int, resumo: string, erros: list<array{agente: string, tipo: string}>|null, retornos: list<array{agente: string, tipo: string, texto: string, repete: string|null, trecho_atual: string|null, trecho_novo: string|null}>, correcao_cliente: list<string>}|string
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
            $optional = fn (string $key) => is_string($item[$key] ?? null) && trim($item[$key]) !== '' ? (string) $item[$key] : null;
            $feedbacks[] = ['agente' => (string) $agent, 'tipo' => (string) $kind, 'texto' => mb_substr($text, 0, 2000),
                'repete' => $optional('repete'), 'trecho_atual' => $optional('trecho_atual'), 'trecho_novo' => $optional('trecho_novo')];
        }
        $correction = array_values(array_filter(array_map(
            fn ($m) => is_string($m) ? mb_substr(trim($m), 0, 4000) : '',
            is_array($json['correcao_cliente'] ?? null) ? $json['correcao_cliente'] : [],
        ), fn (string $m) => $m !== ''));

        return [
            'avaliacao' => (string) $verdict,
            'nota' => max(0, min(10, (int) ($json['nota'] ?? 0))),
            'resumo' => mb_substr(trim((string) ($json['resumo'] ?? '')), 0, 2000),
            'erros' => self::errors($json['erros'] ?? null, $agentKeys),
            'retornos' => $feedbacks,
            'correcao_cliente' => array_slice($correction, 0, 5),
        ];
    }

    /**
     * A classificação é um dado a mais: se vier errada, a revisão vale do mesmo jeito, só sem ela.
     *
     * @param  list<string>  $agentKeys
     * @return list<array{agente: string, tipo: string}>|null
     */
    private static function errors(mixed $items, array $agentKeys): ?array
    {
        if (! is_array($items)) {
            return null;
        }
        $out = [];
        foreach ($items as $item) {
            $agent = is_array($item) ? ($item['agente'] ?? null) : null;
            $type = is_array($item) ? ($item['tipo'] ?? null) : null;
            if (in_array($agent, $agentKeys, true) && is_string($type) && isset(SupervisionReview::ERROR_TYPES[$type])) {
                $out["$agent|$type"] = ['agente' => (string) $agent, 'tipo' => $type];
            }
        }

        return array_values($out);
    }
}
