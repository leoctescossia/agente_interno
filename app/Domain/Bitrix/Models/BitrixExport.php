<?php

namespace App\Domain\Bitrix\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Envio de uma conversa ao Bitrix24. Guarda o que já foi feito: uma nova tentativa continua daí.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property string $status
 * @property int|null $contact_id
 * @property bool $contact_reused
 * @property int|null $deal_id
 * @property Carbon|null $files_sent_at
 * @property Carbon|null $linked_at
 * @property list<int> $notified
 * @property array<string, string>|null $summary o que foi enviado: campo → valor legível
 * @property list<string> $pending
 * @property string|null $error
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class BitrixExport extends DomainModel
{
    use BelongsToTenant;

    public const PENDING = 'pendente';

    public const DONE = 'concluido';

    public const FAILED = 'falhou';

    protected $fillable = ['tenant_id', 'conversation_id', 'status', 'contact_id', 'contact_reused', 'deal_id', 'files_sent_at', 'linked_at', 'notified', 'summary', 'pending', 'error', 'attempts', 'next_attempt_at'];

    protected $attributes = ['status' => self::PENDING, 'contact_id' => null, 'contact_reused' => false, 'deal_id' => null, 'files_sent_at' => null, 'linked_at' => null,
        'notified' => '[]', 'summary' => null, 'pending' => '[]', 'error' => null, 'attempts' => 0, 'next_attempt_at' => null];

    protected function casts(): array
    {
        return ['contact_id' => 'integer', 'contact_reused' => 'boolean', 'deal_id' => 'integer', 'files_sent_at' => 'datetime', 'linked_at' => 'datetime',
            'notified' => 'array', 'summary' => 'encrypted:array', 'pending' => 'array', 'attempts' => 'integer', 'next_attempt_at' => 'datetime'];
    }

    /** @return HasMany<BitrixExportEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(BitrixExportEvent::class, 'export_id');
    }

    /** Histórico: um passo feito ou que falhou. */
    public function record(string $step, bool $ok, string $detail): void
    {
        $this->events()->create(['attempt' => $this->attempts, 'step' => $step, 'ok' => $ok, 'detail' => mb_substr($detail, 0, 500)]);
    }
}
