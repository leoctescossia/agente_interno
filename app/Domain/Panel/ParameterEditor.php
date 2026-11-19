<?php

namespace App\Domain\Panel;

use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowParameter;
use App\Models\User;
use InvalidArgumentException;

/**
 * Parâmetros editáveis (flow_parameters). Só chaves conhecidas: do núcleo (config) ou declaradas pelo
 * fluxo publicado. O valor é convertido e conferido pelo tipo declarado (ou pelo tipo do padrão do núcleo).
 */
final class ParameterEditor
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, array{tipo: string, padrao: mixed, origem: string, descricao: string|null}>
     */
    public function known(?FlowDefinition $definition = null): array
    {
        $known = [];
        $types = (array) config('ane.flow.core_parameter_types'); // chaves com ponto: ler como array, não por config("…$key")
        foreach ((array) config('ane.flow.core_parameters') as $key => $default) {
            $known[$key] = ['tipo' => $types[$key] ?? self::typeOf($default), 'padrao' => $default, 'origem' => 'núcleo', 'descricao' => null];
        }

        $definitions = $definition !== null ? collect([$definition]) : FlowDefinition::query()->with('publishedVersion')->get();
        foreach ($definitions as $def) {
            foreach ($def->publishedVersion?->flow()->parameters() ?? [] as $key => $declared) {
                $known[$key] = [
                    'tipo' => (string) $declared['tipo'],
                    'padrao' => $declared['padrao'] ?? null,
                    'origem' => 'fluxo '.$def->name,
                    'descricao' => $declared['descricao'] ?? null,
                ];
            }
        }
        ksort($known);

        return $known;
    }

    /** Converte o texto do formulário para o tipo do parâmetro. Vazio = nulo (desligado). */
    public function parse(string $key, ?string $raw, ?FlowDefinition $definition = null): mixed
    {
        $info = $this->known($definition)[$key] ?? throw new InvalidArgumentException("Parâmetro `$key` não existe no núcleo nem no fluxo.");
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $value = match ($info['tipo']) {
            'integer' => preg_match('/^-?\d+$/', $raw) === 1 ? (int) $raw : throw new InvalidArgumentException('Esperado número inteiro.'),
            'number' => is_numeric(str_replace(',', '.', $raw)) ? (float) str_replace(',', '.', $raw) : throw new InvalidArgumentException('Esperado número.'),
            'boolean' => match (mb_strtolower($raw)) {
                'true', 'sim', '1' => true,
                'false', 'não', 'nao', '0' => false,
                default => throw new InvalidArgumentException('Esperado sim/não.'),
            },
            'array' => self::jsonList($raw),
            default => $raw,
        };

        return $value;
    }

    public function save(?FlowDefinition $definition, string $key, mixed $value, ?string $description, string $reason, User $user): FlowParameter
    {
        $parameter = FlowParameter::query()->where('flow_definition_id', $definition?->id)->where('key', $key)->first();
        $before = $parameter?->value;

        $parameter ??= new FlowParameter(['flow_definition_id' => $definition?->id, 'key' => $key]);
        $parameter->fill(['value' => $value, 'description' => $description, 'updated_by' => AuditLogger::actor($user)])->save();

        $this->audit->log(AuditLogger::EDIT_PARAMETER, $parameter, ['key' => $key, 'value' => $before], ['key' => $key, 'value' => $value], $reason, $user);

        return $parameter;
    }

    public function delete(FlowParameter $parameter, string $reason, User $user): void
    {
        $this->audit->log(AuditLogger::DELETE_PARAMETER, $parameter, ['key' => $parameter->key, 'value' => $parameter->value], null, $reason, $user);
        $parameter->delete();
    }

    public static function display(mixed $value): string
    {
        return $value === null ? '' : (is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    private static function typeOf(mixed $default): string
    {
        return match (true) {
            is_bool($default) => 'boolean',
            is_int($default) => 'integer',
            is_float($default) => 'number',
            is_array($default) => 'array',
            default => 'string', // inclusive nulo sem tipo: texto livre
        };
    }

    /** @return list<mixed> */
    private static function jsonList(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && array_is_list($decoded)) {
            return $decoded;
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== ''));
    }
}
