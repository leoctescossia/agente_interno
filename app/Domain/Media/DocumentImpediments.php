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
     * Propaganda e aviso impressos na fatura ("Garanta seu desconto", "você pode ter direito"): falam da
     * Tarifa Social a qualquer cliente e não provam que o benefício está ativo (D-166).
     */
    private const NOTICE = '/\b(garanta|saiba|solicite|solicitar|inscreva|cadastre-se|confira|conheca|atualize|podem?|podera|poderao|familias|se voce)\b|\b(tem|ter) direito\b|\binforme (o )?seu nis\b/u';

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
        // "Reclassificada de Res. Baixa Renda para Residencial" é a saída do benefício (antes de separar as frases).
        $text = (string) preg_replace('/reclassificad[ao] de:?[^;\n]{0,60}?para:? *(res(id)?\.? )?residencial(?! *(baixa|desconto))/', ' ', self::fold($value));
        // Segmentos separados (linhas/; /|): um trecho "Benefício Social Cancelado" não invalida
        // outro trecho ativo no mesmo campo, e só ele não caracteriza baixa renda.
        // Frases também são separadas: a propaganda ao lado não apaga o benefício ativo da mesma linha.
        $segments = preg_split('/[\r\n;|]+|(?<=[.!?])\s+/', $text) ?: [$text];
        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '' || preg_match(self::NOTICE, $segment) === 1) {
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

    /**
     * Frase da lei pré-impressa no formulário ("Fatura com redução pela aplicação da Tarifa Social…") numa
     * conta de classe Residencial Normal ou Pleno: não há benefício nela (D-169).
     */
    public static function isFootnoteOnNormalClass(string $value, ?string $class): bool
    {
        return $class !== null && ! self::isLowIncomeClass($class) && preg_match('/residencial (normal|pleno)/', self::fold($class)) === 1
            && ! self::isLowIncome((string) preg_replace('/fatura com reducao pela aplicacao[^;\n]*/', ' ', self::fold($value)));
    }

    /** Na classe da conta não há propaganda nem citação de lei: "Residencial / Tarifa Social" já é o benefício. */
    public static function isLowIncomeClass(?string $class): bool
    {
        return $class !== null && preg_match('/baixa renda|(tarifa|desconto) social/', self::fold($class)) === 1;
    }

    /** "Redução de R$ 17,97 pela aplicação do Desconto Social": o valor abatido nesta conta prova o benefício. */
    public static function statesDiscountAmount(string $value): bool
    {
        return preg_match('/reducao de r\$ ?\d[\d.,]*[^;\n]{0,40}(tarifa|desconto) social/', self::fold($value)) === 1;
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
        $text = self::fold($value);
        // Quantidade em kWh na frase decide sozinha: "Saldo de créditos expirados no ciclo ref 12/26:
        // 0,00 kWh" é zero (antes os dígitos da frase inteira viravam 12260 e encerravam o atendimento).
        if (preg_match_all('/(\d[\d.]*(?:,\d+)?)\s*kwh/', $text, $kwh)) {
            foreach ($kwh[1] as $amount) {
                if ((DocumentValidator::number($amount) ?? 0.0) > 0) {
                    return true;
                }
            }

            return false;
        }
        // Só lê como número um valor que é número (frase com data/referência não é quantidade).
        if (preg_match('/^\s*-?[\d.,]+\s*$/', $value)) {
            return (DocumentValidator::number($value) ?? 0.0) > 0;
        }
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
     * Mensagem padrão de impedimento documental: chama o CLIENTE pelo nome (quem está conversando,
     * não o titular da fatura), diz de quem é a conta quando o titular é outra pessoa, não usa emoji
     * (é uma negativa) e oferece analisar outra conta da família.
     *
     * @param  list<string>  $motivos
     * @param  string|null  $clientName  nome de quem conversa (`nome_cliente`)
     * @param  string|null  $holderName  titular lido na fatura (`titular_nome`)
     */
    public static function message(array $motivos, ?string $clientName = null, ?string $holderName = null): string
    {
        $motivos = self::order($motivos);
        $client = self::firstName($clientName);
        $holder = $holderName !== null && trim($holderName) !== '' ? mb_convert_case(mb_strtolower(trim($holderName)), MB_CASE_TITLE, 'UTF-8') : null;
        // Diz de quem é a conta só quando o titular parece ser outra pessoa (primeiro nome diferente).
        $otherHolder = $holder !== null && ($client === null || self::fold($client) !== self::fold((string) self::firstName($holder)));
        $opening = ($client !== null ? "$client, analisei" : 'Analisei').' a conta que você me enviou'.($otherHolder ? " (em nome de $holder)" : '');
        $offer = 'Mas, se houver outra conta de luz na família, de pais, filhos, irmãos ou cônjuge, pode me enviar que eu fico feliz em analisar essa outra conta!';

        if (in_array(self::ENERGIA_INJETADA, $motivos, true) || $motivos === []) {
            return "$opening e vi que ela já recebe energia injetada, ou seja, a unidade já gera a própria energia. Nesse caso, não conseguimos aplicar o desconto da Alle nessa conta.\n\n$offer";
        }

        return "$opening e vi que ela tem a Tarifa Social (Baixa Renda) ativa. Contas com a Tarifa Social não podem receber o desconto da Alle, por isso não conseguimos ativar o benefício nessa conta.\n\n$offer";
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
