<?php

namespace App\Domain\Media\Consensus;

use App\Domain\Media\DocumentImpediments;
use App\Domain\Media\Validation\DocumentValidator;

/**
 * Consenso determinístico de leituras independentes de um documento (mesma imagem analisada
 * 2–3 vezes por leitores/revisores distintos, com cache independente). O modelo propõe; o backend
 * vota, consolida campos e decide impedimentos (sem gravar valores pessoais nos metadados).
 */
final class MediaConsensus
{
    /**
     * @param  list<array{tipo: string, confianca: float, subtipo: string|null, lado: string|null, qualidade: array<string, bool>, texto_instrucional_detectado: bool}>  $readings
     * @return array{classification: array<string, mixed>, meta: array<string, mixed>}
     */
    public static function classification(array $readings): array
    {
        if ($readings === []) {
            return [self::emptyClassification(), self::emptyClassificationMeta()];
        }
        $total = count($readings);
        $groups = [];
        foreach ($readings as $reading) {
            $tipo = (string) ($reading['tipo'] ?? 'ilegivel');
            $groups[$tipo] ??= ['votos' => 0, 'soma_confianca' => 0.0, 'leituras' => []];
            $groups[$tipo]['votos']++;
            $groups[$tipo]['soma_confianca'] += max(0.0, min(1.0, (float) ($reading['confianca'] ?? 0)));
            $groups[$tipo]['leituras'][] = $reading;
        }
        uasort($groups, fn (array $a, array $b) => $b['votos'] <=> $a['votos'] ?: $b['soma_confianca'] <=> $a['soma_confianca']);
        $winnerType = (string) array_key_first($groups);
        $winner = $groups[$winnerType];
        $winnerReadings = $winner['leituras'];
        $confidence = $winner['soma_confianca'] / max(1, $winner['votos']);

        $subtipo = self::majorityValue(array_map(fn ($r) => $r['subtipo'] ?? null, $winnerReadings));
        $lado = self::majorityValue(array_map(fn ($r) => $r['lado'] ?? null, $winnerReadings));
        $qualityKeys = [];
        foreach ($readings as $r) {
            foreach (array_keys((array) ($r['qualidade'] ?? [])) as $key) {
                $qualityKeys[$key] = true;
            }
        }
        $quality = [];
        foreach (array_keys($qualityKeys) as $key) {
            $yes = count(array_filter($readings, fn ($r) => (bool) ($r['qualidade'][$key] ?? false)));
            $quality[$key] = $yes > $total / 2;
        }
        $instrumental = count(array_filter($readings, fn ($r) => (bool) ($r['texto_instrucional_detectado'] ?? false))) > 0;

        $classification = [
            'tipo' => $winnerType,
            'confianca' => round($confidence, 4),
            'subtipo' => $subtipo,
            'lado' => $lado,
            'qualidade' => $quality,
            'texto_instrucional_detectado' => $instrumental,
        ];
        $meta = [
            'tipo' => $winnerType,
            'votos' => $winner['votos'],
            'total' => $total,
            'unanimidade' => $winner['votos'] === $total,
            'concordancia' => round($winner['votos'] / $total, 3),
            'leituras' => array_map(fn ($r) => ['tipo' => (string) ($r['tipo'] ?? ''), 'confianca' => round((float) ($r['confianca'] ?? 0), 3)], $readings),
        ];

        return ['classification' => $classification, 'meta' => $meta];
    }

    /**
     * Consolida os campos extraídos das leituras independentes, por votação, e aplica a regra de
     * segurança dos impedimentos (qualquer leitura que identifique o impedimento explicitamente o
     * mantém reconhecido, mesmo que outra leitura não o tenha lido).
     *
     * @param  list<array<string, array{valor: mixed, confianca: float, legivel: bool}>>  $readings
     * @return array{fields: array<string, array<string, mixed>>, meta: array<string, mixed>, impedimentos: list<string>}
     */
    public static function fields(array $readings, ?array $names = null): array
    {
        $total = count($readings);
        if ($total === 0) {
            return ['fields' => [], 'meta' => ['campos' => [], 'leituras' => 0, 'impedimentos' => []], 'impedimentos' => []];
        }
        $names ??= array_values(array_unique(array_merge(...array_map('array_keys', $readings))));

        $fields = [];
        $meta = [];
        foreach ($names as $name) {
            $values = [];
            $readingsForField = [];
            foreach ($readings as $reading) {
                $field = $reading[$name] ?? ['valor' => null, 'confianca' => 0.0, 'legivel' => false];
                $readingsForField[] = $field;
                $value = $field['valor'] ?? null;
                if ($value === null) {
                    continue;
                }
                $normalized = self::normalize((string) $value);
                $values[$normalized] ??= ['valor' => $value, 'votos' => 0, 'soma_confianca' => 0.0, 'legivel' => false];
                $values[$normalized]['votos']++;
                $values[$normalized]['soma_confianca'] += max(0.0, min(1.0, (float) ($field['confianca'] ?? 0)));
                $values[$normalized]['legivel'] = $values[$normalized]['legivel'] || (bool) ($field['legivel'] ?? false);
            }

            if ($values === []) {
                $fields[$name] = ['valor' => null, 'confianca' => 0.0, 'legivel' => false];
                $meta[$name] = ['votos' => 0, 'total' => $total, 'concordancia' => 0.0, 'confianca' => 0.0, 'divergente' => false];

                continue;
            }

            uasort($values, fn (array $a, array $b) => $b['votos'] <=> $a['votos'] ?: $b['soma_confianca'] <=> $a['soma_confianca']);
            $winner = reset($values);
            $avgConfidence = $winner['soma_confianca'] / $winner['votos'];
            $agreement = $winner['votos'] / $total;
            // Concordância baixa reduz a confiança (e pode acionar a segunda passada dos obrigatórios).
            $confidence = round($avgConfidence * $agreement, 3);
            $fields[$name] = [
                'valor' => $winner['valor'],
                'confianca' => $confidence,
                'legivel' => $winner['legivel'],
            ];
            $meta[$name] = [
                'votos' => $winner['votos'],
                'total' => $total,
                'concordancia' => round($agreement, 3),
                'confianca' => $confidence,
                'divergente' => $winner['votos'] < $total,
            ];
        }

        // Impedimentos: regra conservadora — se alguma leitura independente reconheceu o benefício/
        // energia injetada com valor válido, ele não é descartado por outra leitura que não o viu.
        $impedimentFields = [
            DocumentImpediments::BAIXA_RENDA => fn (?string $v) => DocumentImpediments::isLowIncome($v),
            'energia_injetada_kwh' => fn (?string $v) => $v !== null && ($n = DocumentValidator::number($v)) !== null && $n > 0,
            'creditos' => fn (?string $v) => DocumentImpediments::hasInjectedCredits($v),
        ];
        foreach ($impedimentFields as $name => $detector) {
            if (! in_array($name, $names, true)) {
                continue;
            }
            $support = [];
            foreach ($readings as $reading) {
                $field = $reading[$name] ?? null;
                if (is_array($field) && $detector(DocumentImpediments::value([$name => $field], $name))) {
                    $support[] = $field;
                }
            }
            if ($support === []) {
                continue;
            }
            $current = $fields[$name] ?? ['valor' => null];
            if ($detector(DocumentImpediments::value([$name => $current], $name))) {
                $meta[$name]['impedimento'] = ['votos' => count($support), 'total' => $total, 'forcado' => false];

                continue;
            }
            usort($support, fn (array $a, array $b) => (float) ($b['confianca'] ?? 0) <=> (float) ($a['confianca'] ?? 0));
            $chosen = $support[0];
            $fields[$name] = [
                'valor' => $chosen['valor'],
                'confianca' => max((float) ($chosen['confianca'] ?? 0), (float) ($fields[$name]['confianca'] ?? 0)),
                'legivel' => (bool) ($chosen['legivel'] ?? true),
            ];
            $meta[$name]['impedimento'] = ['votos' => count($support), 'total' => $total, 'forcado' => true];
        }

        $impedimentos = DocumentImpediments::fromFields($fields, true);

        return [
            'fields' => $fields,
            'meta' => [
                'campos' => $meta,
                'leituras' => $total,
                'impedimentos' => $impedimentos,
            ],
            'impedimentos' => $impedimentos,
        ];
    }

    private static function normalize(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_strtolower($value);
    }

    /** @param list<string|null> $values */
    private static function majorityValue(array $values): ?string
    {
        $counts = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $counts[$value] = ($counts[$value] ?? 0) + 1;
            }
        }
        if ($counts === []) {
            return null;
        }
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return array<string, mixed> */
    private static function emptyClassification(): array
    {
        return ['tipo' => 'ilegivel', 'confianca' => 0.0, 'subtipo' => null, 'lado' => null, 'qualidade' => [], 'texto_instrucional_detectado' => false];
    }

    /** @return array<string, mixed> */
    private static function emptyClassificationMeta(): array
    {
        return ['tipo' => 'ilegivel', 'votos' => 0, 'total' => 0, 'unanimidade' => false, 'concordancia' => 0.0, 'leituras' => []];
    }
}
