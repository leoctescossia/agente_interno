<?php

namespace App\Domain\Llm\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * Termo ou padrão proibido na saída (por tenant).
 *
 * @property string $type
 * @property string $pattern
 * @property string|null $description
 */
class OutputRule extends DomainModel
{
    use BelongsToTenant;

    public const TERM = 'termo_proibido';

    public const REGEX = 'regex_proibida';

    protected $fillable = ['tenant_id', 'type', 'pattern', 'description', 'active'];

    /** @return list<array{type: string, pattern: string}> regras ativas do tenant atual */
    public static function activeRules(): array
    {
        $rules = [];
        foreach (self::query()->where('active', true)->get(['type', 'pattern']) as $rule) {
            $rules[] = ['type' => $rule->type, 'pattern' => $rule->pattern];
        }

        return $rules;
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
