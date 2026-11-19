<?php

namespace App\Domain\Panel\Models;

use App\Domain\Support\DomainModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Auditoria das ações humanas no painel (somente inserção). Não usa o escopo de tenant:
 * há ações globais (usuários), e a leitura no painel filtra pelo tenant explicitamente.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property int|null $user_id
 * @property string $actor
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property mixed $before
 * @property mixed $after
 * @property string|null $reason
 * @property string|null $ip
 * @property Carbon $created_at
 */
class AuditLog extends DomainModel
{
    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'user_id', 'actor', 'action', 'subject_type', 'subject_id', 'before', 'after', 'reason', 'ip'];

    protected function casts(): array
    {
        return ['before' => 'encrypted:json', 'after' => 'encrypted:json'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
