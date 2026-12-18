<?php

namespace App\Domain\Media;

use App\Domain\Media\Validation\DocumentValidator;

/**
 * Impedimentos de elegibilidade que podem estar estampados na fatura (baixa renda/tarifa social,
 * energia injetada/gerada). A fatura prevalece sobre a negativa do cliente: quem tem o benefício
 * pode não saber que ele aparece na conta.
 *
 * Regras determinísticas (sem LLM): texto normalizado do campo extraído.
 */
final class DocumentImpediments
{
    public const BAIXA_RENDA = 'baixa_renda';

    public const ENERGIA_INJETADA = 'energia_injetada';

    public const CAMPOS = ['baixa_renda', 'energia_injetada_kwh', 'creditos'];

    /**
     * @param  array<string, mixed>  $fields  mapa campo => valor ou campo => {valor, confianca, legivel}
     * @return list<string> motivos ordenados por prioridade de mensagem (energia injetada antes de baixa renda)
     */
    public static function fromFields(array $fields, bool $invoice = true): array
    {
        if (! $invoice) {
            return [];
        }

        $motivos = [];
        if (self::hasInjectedEnergy(self::value($fields, 'energia_injetada_kwh'), self::value($fields, 'creditos'))) {
            $motivos[] = self::ENERGIA_INJETADA;
        }
        if (self::isLowIncome(self::value($fields, 'baixa_renda'))) {
            $motivos[] = self::BAIXA_RENDA;
        }

        return self::order($motivos);
    }

    /**
     * @param  list<string>  $motivos
     * @return list<string>
     */
    public static function order(array $motivos): array
    {
        $unique = array_values(array_unique($motivos));
        $ordered = [];
        foreach ([self::ENERGIA_INJETADA, self::BAIXA_RENDA] as $motivo) {
            if (in_array($motivo, $unique, true)) {
                $ordered[] = $motivo;
            }
        }

        return $ordered;
    }

    /** Valor escalar do campo (aceita o envelope {valor, confianca, legivel}). */
    public static function value(array $fields, string $name): ?string
    {
        $raw = $fields[$name] ?? null;
        if (is_array($raw)) {
            $raw = $raw['valor'] ?? null;
        }

        return is_scalar($raw) && trim((string) $raw) !== '' ? trim((string) $raw) : null;
    }

    public static function isLowIncome(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        $text = self::fold($value);
        // Segmentos separados (linhas/; /|): um trecho "Benefício Social Cancelado" não invalida
        // outro trecho ativo no mesmo campo, e só ele não caracteriza baixa renda.
        $segments = preg_split('/[\r\n;|]+/', $text) ?: [$text];
        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }
            if (preg_match('/\b(cancelad[oa]|cancelamento|suspens[oa]|revogad[oa])\b/', $segment) === 1) {
                continue;
            }
            if (str_contains($segment, 'baixa tensao')) {
                // "Baixa tensão" é nível de tensão, não baixa renda.
                $segment = str_replace('baixa tensao', ' ', $segment);
            }
            if (str_contains($segment, 'baixa renda') || str_contains($segment, 'desconto social')
                || str_contains($segment, 'faturada como baixa renda') || str_contains($segment, 'aplicacao do desconto social')) {
                return true;
            }
            if (preg_match('/\bnis\b/', $segment) === 1) {
                return true;
            }
            if (str_contains($segment, 'tarifa social')) {
                // Citação genérica da lei/Tarifa Social sem item de desconto não caracteriza o benefício.
                $genericLaw = str_contains($segment, '10.438') || str_contains($segment, '10438') || str_contains($segment, 'lei 10');
                $hasBenefit = str_contains($segment, 'desconto') || str_contains($segment, 'aplicac')
                    || str_contains($segment, 'enquadr') || str_contains($segment, 'beneficio')
                    || str_contains($segment, 'baixa renda') || str_contains($segment, 'nis')
                    || preg_match('/tarifa social\s*[:=-]?\s*(ativa|ativo|sim)\b/', $segment) === 1;
                if ($hasBenefit || ! $genericLaw) {
                    // "Tarifa Social" isolada também é ambígua (pode ser só a lei); exige algum item
                    // de benefício/desconto ou indicação explícita de atividade.
                    if ($hasBenefit) {
                        return true;
                    }
                }
            }
            if (str_contains($segment, 'luz do povo') || str_contains($segment, 'luzdopovo') || str_contains($segment, 'gov.br')) {
                if (str_contains($segment, 'desconto') || str_contains($segment, 'tarifa social') || str_contains($segment, 'beneficio')) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function hasInjectedEnergy(?string $energiaInjetada, ?string $creditos): bool
    {
        if ($energiaInjetada !== null) {
            $number = DocumentValidator::number($energiaInjetada);
            if ($number !== null) {
                if ($number > 0) {
                    return true;
                }
            } elseif (self::positiveText($energiaInjetada) && ! self::negativeText($energiaInjetada)) {
                return true;
            }
        }

        return self::hasInjectedCredits($creditos);
    }

    public static function hasInjectedCredits(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        $number = DocumentValidator::number($value);
        if ($number !== null) {
            return $number > 0;
        }
        $text = self::fold($value);
        if (self::negativeText($text)) {
            return false;
        }
        if (str_contains($text, 'credito') || str_contains($text, 'kwh') || str_contains($text, 'energia')) {
            return str_contains($text, 'credito') && (str_contains($text, 'energia') || str_contains($text, 'injet')
                || str_contains($text, 'gerad') || str_contains($text, 'kwh') || str_contains($text, 'saldo'));
        }

        return false;
    }

    /**
     * @param  list<string>  $motivos
     */
    public static function message(array $motivos, ?string $name = null): string
    {
        $motivos = self::order($motivos);
        if (in_array(self::ENERGIA_INJETADA, $motivos, true) || $motivos === []) {
            return 'Ah, entendi! 😊 Como sua unidade já recebe energia injetada, não conseguimos aplicar o benefício da Alle.

Mas posso analisar outra conta da sua família. Se tiver, é só me enviar! ⚡💚';
        }

        $firstName = self::firstName($name);
        $greeting = $firstName !== null ? "Entendi, $firstName!" : 'Entendi!';

        return $greeting.' 😊 Como você já recebe o benefício da Baixa Renda, não conseguimos aplicar o desconto da Alle.

Mas posso analisar outra conta da sua família para receber o benefício. Se tiver, é só me enviar! ⚡💚';
    }

    public static function firstName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = $parts[0] ?? '';
        if ($first === '') {
            return null;
        }

        return mb_convert_case(mb_strtolower($first), MB_CASE_TITLE, 'UTF-8');
    }

    private static function positiveText(string $value): bool
    {
        $text = self::fold($value);

        return str_contains($text, 'sim') || str_contains($text, 'injet') || str_contains($text, 'gerad')
            || str_contains($text, 'kwh') || str_contains($text, 'credito');
    }

    private static function negativeText(string $value): bool
    {
        $text = self::fold($value);

        return preg_match('/\b(nao|nenhum|sem|ausente|inexistente|nulo|zero)\b/', $text) === 1
            || str_contains($text, 'nao haver') || str_contains($text, 'nao possui');
    }

    private static function fold(string $value): string
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($value));

        return trim((string) preg_replace('/\s+/', ' ', $ascii));
    }
}
