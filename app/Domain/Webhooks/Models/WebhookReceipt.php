<?php

namespace App\Domain\Webhooks\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma chamada recebida por um webhook de equipe, guardada como chegou.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $team_webhook_id
 * @property Carbon $received_at
 * @property string $method
 * @property string|null $ip
 * @property string|null $user_agent
 * @property array<string, string>|null $headers
 * @property string|null $body
 * @property int $body_bytes
 * @property bool $body_truncated
 * @property string|null $contact
 * @property int $messages_count
 * @property int|null $http_status
 * @property string|null $result
 * @property string|null $error_code
 * @property string|null $error_detail
 * @property string|null $response_body
 * @property int|null $duration_ms
 */
class WebhookReceipt extends DomainModel
{
    use BelongsToTenant;

    protected $table = 'team_webhook_receipts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'headers' => 'array', 'body_truncated' => 'boolean', 'body_bytes' => 'integer', 'messages_count' => 'integer', 'http_status' => 'integer', 'duration_ms' => 'integer'];
    }

    /** @return BelongsTo<TeamWebhook, $this> */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(TeamWebhook::class, 'team_webhook_id');
    }
}
