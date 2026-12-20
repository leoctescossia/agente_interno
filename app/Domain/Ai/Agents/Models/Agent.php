<?php

namespace App\Domain\Ai\Agents\Models;

use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Agente de IA. Esta linha é o rascunho editável; execuções usam a versão publicada.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $key
 * @property string $name
 * @property string $role
 * @property string $kind atendimento | supervisao
 * @property string $avatar_shape
 * @property string $avatar_color
 * @property bool $favorite
 * @property string $instructions
 * @property string $prompt_mode
 * @property string $prompt
 * @property string|null $provider_model_id
 * @property string|null $fallback_model_id
 * @property string|null $effort
 * @property bool $show_reasoning
 * @property int $max_output_tokens
 * @property list<string> $tools
 * @property array<string, mixed> $settings
 * @property string|null $published_version_id
 * @property bool $prompt_outdated
 * @property Carbon|null $archived_at
 * @property Carbon $updated_at
 * @property-read ProviderModel|null $model
 * @property-read ProviderModel|null $fallbackModel
 * @property-read AgentVersion|null $publishedVersion
 */
class Agent extends DomainModel
{
    use BelongsToTenant;

    public const MODE_GENERATED = 'gerado';

    public const MODE_MANUAL = 'manual';

    /** Atende clientes dentro dos fluxos. */
    public const KIND_SERVICE = 'atendimento';

    /** Supervisor, gerente etc.: revisa o trabalho dos agentes de atendimento (D-120). Não entra em fluxos. */
    public const KIND_SUPERVISION = 'supervisao';

    public const KINDS = [self::KIND_SERVICE, self::KIND_SUPERVISION];

    /** Campos do rascunho que entram numa versão (e que a tela compara com a publicada). */
    public const VERSIONED = ['name', 'role', 'instructions', 'prompt_mode', 'prompt', 'provider_model_id', 'fallback_model_id',
        'effort', 'show_reasoning', 'max_output_tokens', 'tools', 'settings'];

    /**
     * O rascunho atual como versão não salva (sem id): usado nas conversas de teste pelo fluxo,
     * para testar as edições antes de publicar. Nunca é usado com clientes reais.
     */
    public function draftVersion(): AgentVersion
    {
        return (new AgentVersion)->forceFill([...$this->only(self::VERSIONED), 'agent_id' => $this->id, 'version' => 0]);
    }

    protected $fillable = ['tenant_id', 'key', 'kind', 'name', 'role', 'avatar_shape', 'avatar_color', 'favorite', 'instructions', 'prompt_mode', 'prompt',
        'provider_model_id', 'fallback_model_id', 'effort', 'show_reasoning', 'max_output_tokens', 'tools', 'settings', 'prompt_outdated'];

    protected $attributes = ['tools' => '[]', 'settings' => '{}', 'instructions' => '', 'prompt' => '', 'role' => '',
        'prompt_mode' => self::MODE_GENERATED, 'show_reasoning' => true, 'max_output_tokens' => 4096, 'favorite' => false,
        'avatar_shape' => 'gota', 'avatar_color' => '#4fbfa8', 'prompt_outdated' => false, 'kind' => self::KIND_SERVICE];

    protected function casts(): array
    {
        return [
            'favorite' => 'boolean',
            'show_reasoning' => 'boolean',
            'prompt_outdated' => 'boolean',
            'max_output_tokens' => 'integer',
            'tools' => 'array',
            'settings' => 'array',
            'archived_at' => 'datetime',
        ];
    }

    /** @param Builder<Agent> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function isSupervisor(): bool
    {
        return $this->kind === self::KIND_SUPERVISION;
    }

    /** Nível na gestão: supervisor revisa turnos; gerente cuida dos supervisores e propõe mudanças (D-121). */
    public const LEVEL_SUPERVISOR = 'supervisor';

    public const LEVEL_MANAGER = 'gerente';

    /** Especialista em modelos de IA (D-161): confere periodicamente o modelo de todos os agentes e propõe trocas. */
    public const LEVEL_MODEL_EXPERT = 'especialista_modelos';

    public const LEVELS = [self::LEVEL_SUPERVISOR, self::LEVEL_MANAGER, self::LEVEL_MODEL_EXPERT];

    /** O que um gerente pode propor (sempre com aprovação humana). */
    public const MANAGER_PERMISSIONS = ['prompt', 'modelo', 'conhecimento', 'parametro', 'fluxo', 'editar_fluxos'];

    /** Permissões de um gerente novo: editar fluxos é liberada à parte (D-124). */
    public const DEFAULT_MANAGER_PERMISSIONS = ['prompt', 'modelo', 'conhecimento', 'parametro', 'fluxo'];

    public const REPORT_PERIODS = ['diario', 'semanal', 'desligado'];

    public function isManager(): bool
    {
        return $this->isSupervisor() && self::supervisionSettings($this->settings)['nivel'] === self::LEVEL_MANAGER;
    }

    public function isModelExpert(): bool
    {
        return $this->isSupervisor() && self::supervisionSettings($this->settings)['nivel'] === self::LEVEL_MODEL_EXPERT;
    }

    /**
     * Configuração de supervisão/gestão (settings do rascunho ou da versão publicada).
     * Supervisor: `supervisiona` são agentes de atendimento. Gerente: `supervisiona` são supervisores.
     * Especialista em modelos: `supervisiona` fica vazio (ele confere todos os agentes); `relatorio` é a frequência
     * da verificação e `sugerir_modelo` libera as propostas de troca.
     *
     * @param  array<string, mixed>  $settings
     * @return array{nivel: string, supervisiona: list<string>, amostragem: int, corrigir_cliente: bool, ajustar_atendente: bool, ajustes_por_dia: int, sugerir_modelo: bool, permissoes: list<string>, relatorio: string, repeticao: int}
     */
    public static function supervisionSettings(array $settings): array
    {
        $ids = $settings['supervisiona'] ?? [];
        $permissions = $settings['permissoes'] ?? self::DEFAULT_MANAGER_PERMISSIONS;
        $report = $settings['relatorio'] ?? 'diario';

        return [
            'nivel' => in_array($settings['nivel'] ?? null, self::LEVELS, true) ? (string) $settings['nivel'] : self::LEVEL_SUPERVISOR,
            'supervisiona' => is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [],
            'amostragem' => max(1, min(100, (int) ($settings['amostragem'] ?? 100))),
            'corrigir_cliente' => (bool) ($settings['corrigir_cliente'] ?? true),
            // D-138: o supervisor troca trechos do prompt do atendente quando um erro se repete.
            'ajustar_atendente' => (bool) ($settings['ajustar_atendente'] ?? false),
            'ajustes_por_dia' => max(1, min(5, (int) ($settings['ajustes_por_dia'] ?? 2))),
            // D-150: nas reuniões que conduz, o supervisor pode propor outro modelo para o atendente; uma pessoa aprova.
            'sugerir_modelo' => (bool) ($settings['sugerir_modelo'] ?? false),
            'permissoes' => is_array($permissions) ? array_values(array_intersect(self::MANAGER_PERMISSIONS, $permissions)) : [],
            'relatorio' => in_array($report, self::REPORT_PERIODS, true) ? $report : 'diario',
            'repeticao' => max(0, min(20, (int) ($settings['repeticao'] ?? 3))),
        ];
    }

    /** @return BelongsTo<ProviderModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'provider_model_id');
    }

    /** @return BelongsTo<ProviderModel, $this> */
    public function fallbackModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'fallback_model_id');
    }

    /** @return BelongsTo<AgentVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(AgentVersion::class, 'published_version_id');
    }

    /** @return HasMany<AgentVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(AgentVersion::class);
    }

    /** O rascunho difere da versão publicada (ou ainda não há versão)? */
    public function hasUnpublishedChanges(): bool
    {
        $published = $this->publishedVersion;
        if ($published === null) {
            return true;
        }
        foreach (self::VERSIONED as $field) {
            if ($this->getAttribute($field) != $published->getAttribute($field)) {
                return true;
            }
        }

        return false;
    }
}
