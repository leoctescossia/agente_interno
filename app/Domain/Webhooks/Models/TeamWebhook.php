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
 * @property bool $distribution_enabled reparte os clientes novos entre os atendentes da equipe
 * @property list<string> $distribution_paused atendentes que não recebem clientes novos
 * @property int $distribution_window_h
 * @property bool $send_images manda as imagens do agente pela API da Meta, em vez de um link no texto
 * @property string|null $outbound_log_url agregador que recebe o aviso de cada imagem enviada
 * @property string $outbound_sent_by
 * @property array<string, mixed>|null $follow_up configuração do follow-up de leads
 * @property-read Tenant $tenant
 * @property-read ApiClient $apiClient
 * @property-read Workflow|null $workflow
 */
class TeamWebhook extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'supervisor_id', 'workflow_id', 'api_client_id', 'enabled', 'token_hash', 'token', 'wait_s', 'last_received_at', 'meta_token', 'distribution_enabled', 'distribution_paused', 'distribution_window_h', 'send_images', 'outbound_log_url', 'outbound_sent_by', 'follow_up'];

    protected $hidden = ['token', 'token_hash', 'meta_token'];

    protected $attributes = ['enabled' => false, 'distribution_enabled' => false, 'distribution_paused' => '[]', 'distribution_window_h' => 24, 'send_images' => false, 'outbound_sent_by' => 'ane'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'token' => 'encrypted', 'meta_token' => 'encrypted', 'send_images' => 'boolean', 'wait_s' => 'integer', 'last_received_at' => 'datetime',
            'distribution_enabled' => 'boolean', 'distribution_paused' => 'array', 'distribution_window_h' => 'integer', 'follow_up' => 'array'];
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
