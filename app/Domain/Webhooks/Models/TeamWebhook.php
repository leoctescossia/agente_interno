<?php

namespace App\Domain\Webhooks\Models;

use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Webhook de entrada de uma equipe (D-157).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $supervisor_id
 * @property string|null $workflow_id
 * @property string $api_client_id
 * @property bool $enabled
 * @property string $token_hash
 * @property string $token
 * @property string|null $meta_token abre os arquivos do WhatsApp na Meta
 * @property int $wait_s
 * @property Carbon|null $last_received_at
 * @property-read Tenant $tenant
 * @property-read ApiClient $apiClient
 * @property-read Workflow|null $workflow
 */
class TeamWebhook extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'supervisor_id', 'workflow_id', 'api_client_id', 'enabled', 'token_hash', 'token', 'wait_s', 'last_received_at', 'meta_token'];

    protected $hidden = ['token', 'token_hash', 'meta_token'];

    protected $attributes = ['enabled' => false];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'token' => 'encrypted', 'meta_token' => 'encrypted', 'wait_s' => 'integer', 'last_received_at' => 'datetime'];
    }

    /** @return BelongsTo<ApiClient, $this> */
    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }

    /** @return BelongsTo<Workflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    /** O fluxo da equipe existe, não foi arquivado e tem versão publicada. */
    public function hasUsableWorkflow(): bool
    {
        return $this->workflow !== null && $this->workflow->archived_at === null && $this->workflow->published_version_id !== null;
    }
}
