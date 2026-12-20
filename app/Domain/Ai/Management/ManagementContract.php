<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Supervision\Models\AgentFeedback;

/** Formato do relatório de um gerente (acrescentado ao prompt dele na execução). */
final class ManagementContract
{
    private const PERMISSION_HELP = [
        'prompt' => '`prompt`: reescrever o prompt de um agente de atendimento. Preencha `agente` e `novo_prompt` com o prompt COMPLETO já corrigido (mantenha o que funciona; mude só o necessário).',
        'modelo' => '`modelo`: trocar o modelo de um agente. Preencha `agente`, `modelo` (referência, ex.: `m2`) e, se quiser, `contingencia`. Pese custo e qualidade.',
        'conhecimento' => '`conhecimento`: novo item para a base de conhecimento quando faltou informação ou ela estava errada. Preencha `documento_titulo`, `documento_categoria` (minúsculas, ex.: `instalacao`) e `documento_conteudo`. Só proponha fatos que aparecem no material (ex.: corrigidos por supervisores); nunca invente.',
        'parametro' => '`parametro`: mudar um parâmetro do fluxo. Preencha `parametro` e `valor` (número).',
        'fluxo' => '`fluxo`: mudança na estrutura do fluxo (passagens de vez, condições, novo agente). Descreva em `descricao`; uma pessoa faz no editor.',
        'ativar_fluxo' => '`ativar_fluxo`: pôr para atender os clientes um fluxo SEU, já salvo sem problemas com `salvar_fluxo`. Preencha `fluxo_id` e explique em `motivo` o que muda em relação ao ativo.',
    ];

    /** @param list<string> $permissions */
    public static function instructions(array $permissions): string
    {
        $kinds = self::kindsHelp($permissions);

        return implode("\n", [
            '# Como entregar a análise',
            'Você analisa a operação do período: o trabalho dos supervisores e dos agentes de atendimento. Responda só com o objeto JSON pedido:',
            '- `relatorio`: relatório em markdown para a pessoa responsável. Comece pelo que importa (problemas e riscos), depois o que vai bem, e diga o que você propôs e por quê. Seja objetivo.',
            '- `retornos_supervisores`: retornos aos supervisores (`bronca`, `sugestao` ou `elogio`), por exemplo quando uma revisão foi injusta, deixou passar um erro ou a correção ao cliente estava errada. Lista vazia se não houver.',
            '- `propostas`: mudanças no sistema. Toda proposta só vale depois que uma pessoa aprovar. Proponha só o que tiver evidência no material, com `titulo` curto e `motivo` citando a evidência. Lista vazia se nada precisar mudar.',
            $kinds !== [] ? 'Tipos de proposta que você pode fazer:' : 'Você não tem permissão para propor mudanças: deixe `propostas` vazia.',
            ...$kinds,
            'Campos que não se aplicam ao tipo ficam null.',
        ]);
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function kindsHelp(array $permissions): array
    {
        return array_map(fn (string $p) => '- '.self::PERMISSION_HELP[$p], ManagementProposal::kindsFor($permissions));
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $supervisorKeys
     * @return array<string, mixed>
     */
    public static function schema(array $permissions, array $supervisorKeys): array
    {
        $nullable = fn (string $description = '') => ['type' => ['string', 'null'], ...($description !== '' ? ['description' => $description] : [])];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['relatorio', 'retornos_supervisores', 'propostas'],
            'properties' => [
                'relatorio' => ['type' => 'string'],
                'retornos_supervisores' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['supervisor', 'tipo', 'texto'],
                    'properties' => [
                        'supervisor' => ['type' => 'string', 'enum' => $supervisorKeys !== [] ? $supervisorKeys : ['nenhum']],
                        'tipo' => ['type' => 'string', 'enum' => AgentFeedback::KINDS],
                        'texto' => ['type' => 'string'],
                    ],
                ]],
                'propostas' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['tipo', 'titulo', 'motivo', 'agente', 'novo_prompt', 'modelo', 'contingencia', 'documento_titulo', 'documento_categoria',
                        'documento_conteudo', 'parametro', 'valor', 'descricao', 'fluxo_id'],
                    'properties' => [
                        'tipo' => ['type' => 'string', 'enum' => ($kinds = ManagementProposal::kindsFor($permissions)) !== [] ? $kinds : ['nenhum']],
                        'titulo' => ['type' => 'string'],
                        'motivo' => ['type' => 'string'],
                        'agente' => $nullable('chave do agente de atendimento'),
                        'novo_prompt' => $nullable(),
                        'modelo' => $nullable('referência do modelo, ex.: m2'),
                        'contingencia' => $nullable('referência do modelo de contingência'),
                        'documento_titulo' => $nullable(),
                        'documento_categoria' => $nullable(),
                        'documento_conteudo' => $nullable(),
                        'parametro' => $nullable(),
                        'valor' => $nullable('novo valor do parâmetro, como texto'),
                        'descricao' => $nullable(),
                        'fluxo_id' => $nullable('id de um fluxo seu (ativar_fluxo)'),
                    ],
                ]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $supervisorKeys
     * @return array{relatorio: string, retornos_supervisores: list<array{supervisor: string, tipo: string, texto: string}>, propostas: list<array<string, mixed>>}|string
     */
    public static function parse(?array $json, array $supervisorKeys): array|string
    {
        if ($json === null) {
            return 'A resposta não é um objeto JSON.';
        }
        $report = trim((string) ($json['relatorio'] ?? ''));
        if ($report === '') {
            return '`relatorio` não pode ficar vazio.';
        }
        $feedbacks = [];
        foreach (is_array($json['retornos_supervisores'] ?? null) ? $json['retornos_supervisores'] : [] as $item) {
            if (is_array($item) && in_array($item['supervisor'] ?? null, $supervisorKeys, true) && in_array($item['tipo'] ?? null, AgentFeedback::KINDS, true)
                && trim((string) ($item['texto'] ?? '')) !== '') {
                $feedbacks[] = ['supervisor' => (string) $item['supervisor'], 'tipo' => (string) $item['tipo'], 'texto' => mb_substr(trim((string) $item['texto']), 0, 2000)];
            }
        }
        $proposals = array_values(array_filter(is_array($json['propostas'] ?? null) ? $json['propostas'] : [], 'is_array'));

        return ['relatorio' => mb_substr($report, 0, 30000), 'retornos_supervisores' => $feedbacks, 'propostas' => array_slice($proposals, 0, 10)];
    }
}
