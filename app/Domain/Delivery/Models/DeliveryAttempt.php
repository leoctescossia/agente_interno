<?php

namespace App\Domain\Delivery\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * @property string $delivery_id
 * @property int|null $http_status
 * @property int $latency_ms
 * @property string|null $error
 * @property string|null $response_excerpt
 * @property Carbon $created_at
 */
class DeliveryAttempt extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'delivery_id', 'http_status', 'latency_ms', 'error', 'response_excerpt'];
}
