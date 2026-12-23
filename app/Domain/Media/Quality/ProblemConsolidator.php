<?php

namespace App\Domain\Media\Quality;

use App\Domain\Media\MediaProblem;
use App\Domain\Support\Parameters\ParameterSnapshot;

/**
 * Consolida métricas determinísticas + sinais do modelo + extração na lista padronizada de problemas (B.12).
 * Qualidade só vira problema quando métrica E modelo concordam, ou quando a métrica está muito fora (crítico).
 */
final class ProblemConsolidator
{
    /** Sem obrigatórios no fluxo, o que basta ter lido para o corte de uma foto de fatura não importar. */
    private const INVOICE_ESSENTIALS = ['titular_nome' => null, 'distribuidora' => null,
        'valor_total' => '/,\d{2}$/', 'vencimento' => '~^\d{2}/\d{2}/\d{4}$~'];

    /**
     * @param  array{foco: float, brilho: float, reflexo: float}|null  $metrics
     * @param  array<string, mixed>  $classification
     * @param  array<string, array<string, mixed>>  $fields  {valor, confianca, legivel, ...}
     * @param  list<string>  $required  campos obrigatórios (declarados pelo fluxo)
     * @param  list<string>  $customTypes  tipos cadastrados no nó Mídia, tratados como documento (D-123)
     * @param  bool  $fromPdf  página gerada do PDF (não é foto: não pode sair cortada)
     * @return list<string>
     */
    public function consolidate(?array $metrics, array $classification, array $fields, array $required, ParameterSnapshot $p, array $customTypes = [], bool $fromPdf = false): array
    {
        $problems = [];
        $model = (array) ($classification['qualidade'] ?? []);

        if ($classification['tipo'] === 'ilegivel') {
            $problems[] = MediaProblem::ILEGIVEL;
        }

        if ($metrics !== null) {
            $checks = [
                MediaProblem::DESFOCADO => [$metrics['foco'] < (float) $p->get('qualidade.foco_min'), $metrics['foco'] < (float) $p->get('qualidade.foco_critico'), $model['desfocado'] ?? false],
                MediaProblem::ESCURO => [$metrics['brilho'] < (float) $p->get('qualidade.brilho_min'), $metrics['brilho'] < (float) $p->get('qualidade.brilho_critico'), $model['escuro'] ?? false],
                MediaProblem::REFLEXO => [$metrics['reflexo'] > (float) $p->get('qualidade.reflexo_max'), $metrics['reflexo'] > (float) $p->get('qualidade.reflexo_critico'), $model['reflexo'] ?? false],
            ];
            foreach ($checks as $problem => [$outOfRange, $critical, $modelSays]) {
                // Página de PDF é branca e a métrica de reflexo estoura sozinha: só vale se o modelo também vir.
                if (($outOfRange && $modelSays) || ($critical && ! ($fromPdf && $problem === MediaProblem::REFLEXO))) {
                    $problems[] = $problem;
                }
            }
        }

        // Só foto pode sair cortada: página de PDF é gerada do próprio arquivo, sem cantos de papel.
        // Corte só invalida quando custa informação: com todos os campos obrigatórios lidos, legíveis e
        // confiáveis, o corte está fora do que importa (ex.: print da fatura digital que termina no
        // meio da página 2, de propaganda; print nunca mostra os cantos do papel).
        $essential = $required !== [] ? $required : ($classification['tipo'] === 'fatura_energia' ? array_keys(self::INVOICE_ESSENTIALS) : []);
        $requiredRead = $essential !== [] && array_filter($essential, fn ($f) => ($fields[$f]['valor'] ?? null) === null || ! ($fields[$f]['legivel'] ?? false)
            || (float) ($fields[$f]['confianca'] ?? 0) < (float) $p->get('midia.campo_confianca_min')
            // Número cortado pela borda sai pela metade ("R$ 28", "11/1"): o formato precisa estar inteiro.
            || ($required === [] && self::INVOICE_ESSENTIALS[$f] !== null && preg_match(self::INVOICE_ESSENTIALS[$f], (string) $fields[$f]['valor']) !== 1)) === [];
        if (! $fromPdf && ($model['cortado'] ?? false) && ! ($model['cantos_visiveis'] ?? true) && ! $requiredRead) {
            $problems[] = MediaProblem::CORTADO;
        }

        if (in_array($classification['tipo'], ['fatura_energia', 'documento_identidade', ...$customTypes], true)) {
            $relevant = $required !== [] ? array_intersect_key($fields, array_flip($required)) : $fields;

            $missing = array_filter($required, fn ($f) => ($fields[$f]['valor'] ?? null) === null);
            if ($missing !== []) {
                $problems[] = MediaProblem::INCOMPLETO;
            }

            // Sem campos obrigatórios declarados não dá para separar "ilegível" de "não existe no documento".
            $unreadable = array_filter($relevant, fn ($f) => ! $f['legivel']);
            if ($required !== [] && count($unreadable) > count($relevant) / 2) {
                $problems[] = MediaProblem::ILEGIVEL;
            }

            // Confiança baixa só pesa nos campos que o fluxo exige: sem obrigatórios declarados, um campo
            // opcional incerto (ex.: endereço) não pode invalidar a fatura inteira.
            $low = $required === [] ? [] : array_filter($relevant, fn ($f) => $f['valor'] !== null && $f['confianca'] < (float) $p->get('midia.campo_confianca_min'));
            if ($low !== []) {
                $problems[] = MediaProblem::BAIXA_CONFIANCA;
            }
        }

        return array_values(array_unique($problems));
    }
}
