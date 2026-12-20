<?php

namespace App\Domain\Ai\Management\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Mudança no sistema proposta por um gerente ou, só para o modelo do atendente, por um supervisor (D-150). Só vale depois que uma pessoa aprova (D-121).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $manager_id
 * @property string|null $report_id
 * @property string|null $meeting_id
 * @property string|null $alert_id aviso de delírio que motivou a correção (D-152)
 * @property string $kind
 * @property string|null $target_agent_id
 * @property string $title
 * @property string $rationale
 * @property array<string, mixed> $payload
 * @property array<string, mixed>|null $before
 * @property string $status
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property array<string, mixed>|null $result
 * @property Carbon $created_at
 * @property-read Agent $manager
 * @property-read Agent|null $targetAgent
 * @property-read ManagementReport|null $report
 */
class ManagementProposal extends DomainModel
{
    use BelongsToTenant;

    public const PROMPT = 'prompt';

    public const MODEL = 'modelo';

    public const KNOWLEDGE = 'conhecimento';

    public const PARAMETER = 'parametro';

    /** Mudança estrutural no fluxo: recomendação; a pessoa faz no editor. */
    public const FLOW = 'fluxo';

    /** Ativar um fluxo que o gerente criou (D-124); vem da permissão `editar_fluxos`. */
    public const ACTIVATE_FLOW = 'ativar_fluxo';

    /** Retirar orientações erradas que o agente lê; só sai da análise de um aviso de delírio (D-152), não é permissão de gerente. */
    public const GUIDANCE = 'orientacao';

    public const KINDS = [self::PROMPT, self::MODEL, self::KNOWLEDGE, self::PARAMETER, self::FLOW, self::ACTIVATE_FLOW];

    /**
     * Tipos de proposta liberados pelas permissões de um gerente.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function kindsFor(array $permissions): array
    {
        $kinds = array_values(array_intersect($permissions, [self::PROMPT, self::MODEL, self::KNOWLEDGE, self::PARAMETER, self::FLOW]));

        return in_array('editar_fluxos', $permissions, true) ? [...$kinds, self::ACTIVATE_FLOW] : $kinds;
    }

    public const PENDING = 'pendente';

    public const APPLIED = 'aplicada';

    /** Aprovada, mas a execução é manual (fluxo). */
    public const ACCEPTED = 'aceita';

    public const REJECTED = 'recusada';

    /** O alvo mudou depois da proposta: aplicar sobrescreveria outra alteração. */
    public const STALE = 'obsoleta';

    /** Parâmetros que um gerente pode propor mudar (os de calibração de mídia ficam de fora). */
    public const PARAMETERS = [
        'execucao.max_passos', 'execucao.max_transferencias', 'execucao.max_custo_micros', 'agente.max_rodadas_ferramentas',
        'agente.tentativas_formato', 'historico.interacoes', 'saida.max_mensagens', 'saida.max_caracteres',
        'conhecimento.k', 'conhecimento.limiar_similaridade',
    ];

    protected $fillable = ['tenant_id', 'manager_id', 'report_id', 'meeting_id', 'alert_id', 'kind', 'target_agent_id', 'title', 'rationale', 'payload', 'before', 'status',
        'decided_by', 'decided_at', 'decision_note', 'result'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['payload' => 'array', 'before' => 'array', 'result' => 'array', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'manager_id');
    }

    /** @return BelongsTo<Agent, $this> */
    public function targetAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'target_agent_id');
    }

    /** @return BelongsTo<ManagementReport, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(ManagementReport::class, 'report_id');
    }
}
