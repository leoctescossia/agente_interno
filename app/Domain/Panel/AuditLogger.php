<?php

namespace App\Domain\Panel;

use App\Domain\Panel\Models\AuditLog;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Registra ações humanas do painel (§15): quem, quando, o quê, antes, depois e motivo.
 */
final class AuditLogger
{
    public const REVEAL_PII = 'reveal_pii';

    public const EDIT_STATE = 'edit_state';

    public const HANDOFF = 'handoff';

    public const RESUME = 'resume';

    public const PUBLISH_FLOW = 'publish_flow';

    public const IMPORT_FLOW = 'import_flow';

    public const MIGRATE_CONVERSATIONS = 'migrate_conversations';

    public const EDIT_PARAMETER = 'edit_parameter';

    public const DELETE_PARAMETER = 'delete_parameter';

    public const EDIT_TEMPLATE = 'edit_template';

    public const KNOWLEDGE = 'knowledge';

    public const REDELIVER = 'redeliver';

    public const DRY_RUN = 'dry_run';

    public const SIMULATOR = 'simulator';

    public const PREVIEW_FILE = 'preview_file';

    public const USER = 'user';

    public const SETTINGS = 'settings';

    public const ASSISTANT_READ = 'assistant_read';

    public function __construct(private readonly TenantContext $tenants) {}

    public function log(string $action, ?Model $subject = null, mixed $before = null, mixed $after = null, ?string $reason = null, ?User $user = null): AuditLog
    {
        $user ??= auth()->user() instanceof User ? auth()->user() : null;

        return AuditLog::create([
            'tenant_id' => $this->tenants->current()?->id,
            'user_id' => $user?->id,
            'actor' => self::actor($user),
            'action' => $action,
            'subject_type' => $subject !== null ? class_basename($subject) : null,
            'subject_id' => $subject !== null ? (string) $subject->getKey() : null,
            'before' => $before,
            'after' => $after,
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    /** Identificação gravada nos campos `actor`/`updated_by`/`published_by` do domínio. */
    public static function actor(?User $user = null): string
    {
        $user ??= auth()->user() instanceof User ? auth()->user() : null;

        return $user !== null ? 'painel:'.$user->email : 'painel';
    }
}
