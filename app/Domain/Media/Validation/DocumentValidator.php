<?php

namespace App\Domain\Media\Validation;

use App\Domain\Support\Validators\BrDates;
use App\Domain\Support\Validators\Cnpj;
use App\Domain\Support\Validators\Cpf;
use Illuminate\Support\Carbon;

/**
 * Validação determinística dos campos extraídos (B.11). Uma validação reprovada NÃO apaga o campo:
 * é informada ao fluxo (pode ser erro de leitura, e a resposta certa é pedir outra foto).
 */
final class DocumentValidator
{
    /**
     * @param  array<string, array<string, mixed>>  $fields  {valor, confianca, legivel, ...}
     * @return array<string, array{ok: bool, regra: string, detalhe?: string}>
     */
    public function validate(string $type, array $fields, Carbon $today, ?int $maxInvoiceAgeMonths): array
    {
        $v = [];
        $value = fn (string $f) => $fields[$f]['valor'] ?? null;

        if ($type === 'documento_identidade') {
            if (($cpf = $value('cpf')) !== null) {
                $v['cpf'] = ['ok' => Cpf::isValid($cpf), 'regra' => 'cpf_digitos'];
            }
            if (($validade = $value('validade')) !== null) {
                $date = BrDates::date($validade);
                $v['validade'] = $date === null
                    ? ['ok' => false, 'regra' => 'data_invalida']
                    : ['ok' => $date->greaterThanOrEqualTo($today->copy()->startOfDay()), 'regra' => 'nao_vencido', 'detalhe' => $date->toDateString()];
            }
        }

        if ($type === 'fatura_energia') {
            // O CPF/CNPJ do titular não é conferido: várias distribuidoras o imprimem escondido (***.733.40*-**) (D-156).
            $reference = BrDates::month($value('mes_referencia'));
            if ($value('mes_referencia') !== null) {
                $v['mes_referencia'] = $reference === null ? ['ok' => false, 'regra' => 'mes_invalido'] : ['ok' => true, 'regra' => 'mes_valido', 'detalhe' => $reference->format('Y-m')];
                if ($reference !== null && $maxInvoiceAgeMonths !== null) {
                    $age = (int) $reference->diffInMonths($today->copy()->startOfMonth());
                    $v['idade_fatura'] = ['ok' => $age <= $maxInvoiceAgeMonths, 'regra' => 'idade_maxima', 'detalhe' => "$age meses"];
                }
            }
            if (($due = $value('vencimento')) !== null) {
                $dueDate = BrDates::date($due);
                $v['vencimento'] = ['ok' => $dueDate !== null, 'regra' => 'data_valida'];
                if ($dueDate !== null && $reference !== null) {
                    $v['coerencia_vencimento'] = ['ok' => $dueDate->greaterThanOrEqualTo($reference), 'regra' => 'vencimento_apos_referencia'];
                }
            }
            foreach (['valor_total', 'consumo_kwh', 'energia_injetada_kwh'] as $numeric) {
                if (($raw = $value($numeric)) !== null) {
                    $number = self::number($raw);
                    $v[$numeric] = ['ok' => $number !== null && $number >= 0, 'regra' => 'numero_nao_negativo'];
                }
            }
        }

        return $v;
    }

    /**
     * Validação genérica dos tipos cadastrados no nó Mídia (D-123), pelo tipo de cada campo.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, array{descricao: string, tipo: string}>  $definitions
     * @return array<string, array{ok: bool, regra: string, detalhe?: string}>
     */
    public function validateCustom(array $fields, array $definitions): array
    {
        $v = [];
        foreach ($definitions as $name => $definition) {
            $raw = $fields[$name]['valor'] ?? null;
            if (! is_string($raw) || $raw === '') {
                continue;
            }
            $check = match ($definition['tipo']) {
                'documento' => strlen((string) preg_replace('/\D/', '', $raw)) === 11 ? ['ok' => Cpf::isValid($raw), 'regra' => 'cpf_digitos'] : ['ok' => Cnpj::isValid($raw), 'regra' => 'cnpj_digitos'],
                'data' => ['ok' => BrDates::date($raw) !== null, 'regra' => 'data_valida'],
                'numero', 'valor' => ['ok' => self::number($raw) !== null, 'regra' => 'numero_valido'],
                default => null,
            };
            if ($check !== null) {
                $v[$name] = $check;
            }
        }

        return $v;
    }

    /**
     * Cruza os campos com a camada de texto do PDF (B.10). Encontrado → confirmado_por_texto;
     * não encontrado → confiança rebaixada e marca divergente_do_texto.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, array{descricao: string, tipo?: string}>  $definitions
     * @return array<string, array<string, mixed>>
     */
    public function crossCheck(array $fields, array $definitions, string $text, float $penalty): array
    {
        $plain = self::fold($text);
        $digits = (string) preg_replace('/\D/', '', $text);

        foreach ($fields as $name => $field) {
            // `resumo`: o modelo monta o valor a partir de várias partes do documento (ex.: histórico de
            // consumo, lista de itens), então ele nunca aparece literal no texto e não é conferido.
            if (($field['valor'] ?? null) === null || ! self::checkable($definitions[$name] ?? [])) {
                continue;
            }
            $value = (string) $field['valor'];
            $found = match ($definitions[$name]['tipo'] ?? 'texto') {
                'documento', 'codigo' => ($d = (string) preg_replace('/\D/', '', $value)) !== '' && str_contains($digits, $d),
                // O PDF escreve "1.132,53" e o campo vem "1132,53": o ponto de milhar não conta.
                'valor', 'numero' => self::number($value) !== null && str_contains(self::withoutThousands($plain), self::withoutThousands(self::fold($value))),
                default => self::containsText($plain, $value),
            };

            $fields[$name]['confirmado_por_texto'] = $found;
            if (! $found) {
                $fields[$name]['confianca'] = round((float) $field['confianca'] * $penalty, 3);
                $fields[$name]['divergente_do_texto'] = true;
            }
        }

        return $fields;
    }

    /**
     * O texto do PDF traz os dados do documento? Basta um campo conferível encontrado. Na CNH-e e
     * em outros PDFs em que os dados estão numa imagem, o texto embutido é só cabeçalho/assinatura
     * digital: aí ele não serve de conferência e não pode rebaixar a leitura do modelo.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, array{descricao: string, tipo?: string}>  $definitions
     */
    public function textHasData(array $fields, array $definitions, string $text): bool
    {
        $checked = array_filter($this->crossCheck($fields, $definitions, $text, 1.0), fn (array $f) => array_key_exists('confirmado_por_texto', $f));

        return $checked === [] || in_array(true, array_column($checked, 'confirmado_por_texto'), true);
    }

    /**
     * `resumo` (montado de várias partes) e `classificacao` (julgamento do modelo: tipo, lado) nunca
     * aparecem literais no texto: não são conferidos.
     *
     * @param  array<string, mixed>  $definition
     */
    private static function checkable(array $definition): bool
    {
        return ! in_array($definition['tipo'] ?? null, ['resumo', 'classificacao'], true);
    }

    public static function number(string $value): ?float
    {
        $clean = (string) preg_replace('/[^\d,.-]/', '', $value);
        if ($clean === '') {
            return null;
        }
        $normalized = str_contains($clean, ',') ? str_replace(['.', ','], ['', '.'], $clean) : $clean;

        return is_numeric($normalized) ? (float) $normalized : null;
    }

    /**
     * Valores multilinha/multicoluna (ex.: endereço quebrado em linhas, débitos separados por `;`)
     * podem vir remontados pelo modelo: fora da ordem do texto do PDF, ou com vírgulas no lugar das
     * quebras (D-168). Confirma quando o valor inteiro aparece ou quando cada trecho aparece no texto,
     * sem contar a pontuação. Número solto anda junto com o trecho anterior ("rua x, 40" → "rua x 40").
     */
    private static function containsText(string $plain, string $value): bool
    {
        if (str_contains($plain, self::fold($value))) {
            return true;
        }

        $parts = [];
        foreach (preg_split('~[\r\n;,/]+|\s-\s~', $value) ?: [] as $piece) {
            $piece = self::words($piece);
            if ($piece === '') {
                continue;
            }
            if ($parts !== [] && preg_match('/^\d+[a-z]?$/', $piece) === 1) {
                $parts[array_key_last($parts)] .= " $piece";
            } else {
                $parts[] = $piece;
            }
        }
        // Espaços nas pontas: só casa palavra inteira ("40" não confirma "4").
        $words = ' '.self::words($plain).' ';

        return $parts !== [] && array_filter($parts, fn (string $part) => ! str_contains($words, " $part ")) === [];
    }

    private static function withoutThousands(string $text): string
    {
        return (string) preg_replace('/(?<=\d)\.(?=\d{3}(?!\d))/', '', $text);
    }

    private static function words(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', self::fold($text)));
    }

    private static function fold(string $text): string
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($text));

        return (string) preg_replace('/\s+/', ' ', $ascii);
    }
}
