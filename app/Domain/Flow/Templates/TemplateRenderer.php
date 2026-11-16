<?php

namespace App\Domain\Flow\Templates;

use App\Domain\Flow\Exceptions\FlowRuntimeError;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Templates de mensagem com sintaxe mínima e segura: {{ variavel }} e {{ variavel | filtro | filtro }}.
 * Sem Blade, sem eval, sem acesso a objetos. Filtros em lista branca.
 */
final class TemplateRenderer
{
    public const FILTERS = ['primeiro_nome', 'maiusculas', 'minusculas', 'titulo', 'moeda', 'data'];

    private const PLACEHOLDER = '/\{\{\s*([a-z_][a-z0-9_]*)\s*((?:\|\s*[a-z_]+\s*)*)\}\}/';

    /**
     * Variáveis usadas no texto, ou erros de sintaxe.
     *
     * @return array{variables: list<string>, errors: list<string>}
     */
    public static function analyze(string $body): array
    {
        $errors = [];
        $variables = [];

        preg_match_all(self::PLACEHOLDER, $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $variables[] = $match[1];
            foreach (self::filters($match[2]) as $filter) {
                if (! in_array($filter, self::FILTERS, true)) {
                    $errors[] = "filtro desconhecido `$filter`";
                }
            }
        }

        $withoutValid = (string) preg_replace(self::PLACEHOLDER, '', $body);
        if (str_contains($withoutValid, '{{') || str_contains($withoutValid, '}}')) {
            $errors[] = 'marcação {{ }} malformada';
        }

        return ['variables' => array_values(array_unique($variables)), 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    public function render(string $body, array $variables): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, function (array $m) use ($variables): string {
            if (! array_key_exists($m[1], $variables)) {
                throw new FlowRuntimeError("Variável de template sem valor: {$m[1]}");
            }
            $value = $variables[$m[1]];
            foreach (self::filters($m[2]) as $filter) {
                $value = $this->applyFilter($filter, $value);
            }

            return self::stringify($value);
        }, $body);
    }

    /** @return list<string> */
    private static function filters(string $chain): array
    {
        return array_values(array_filter(array_map('trim', explode('|', $chain)), fn ($f) => $f !== ''));
    }

    private function applyFilter(string $filter, mixed $value): mixed
    {
        $text = self::stringify($value);

        return match ($filter) {
            'primeiro_nome' => mb_convert_case(explode(' ', trim($text))[0], MB_CASE_TITLE),
            'maiusculas' => mb_strtoupper($text),
            'minusculas' => mb_strtolower($text),
            'titulo' => mb_convert_case(mb_strtolower($text), MB_CASE_TITLE),
            'moeda' => is_numeric($value) ? 'R$ '.number_format((float) $value, 2, ',', '.') : $text,
            'data' => $this->formatDate($text),
            default => throw new FlowRuntimeError("Filtro desconhecido: $filter"),
        };
    }

    private function formatDate(string $text): string
    {
        try {
            return Carbon::parse($text)->format('d/m/Y');
        } catch (Throwable) {
            return $text;
        }
    }

    private static function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'sim' : 'não',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }
}
