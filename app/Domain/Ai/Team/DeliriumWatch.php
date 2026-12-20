<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Panel\Simulator;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa na hora quando um agente começa a delirar (D-151): afirma sem base, insiste no mesmo erro ou
 * ignora o que o cliente informou em várias respostas seguidas. Roda depois de cada revisão; ao abrir o aviso, pede a análise da causa (D-152).
 */
final class DeliriumWatch
{
    /** Das últimas WINDOW respostas revisadas, TRIGGER com delírio abrem o alerta; CALM ou menos fecham. */
    private const WINDOW = 10;

    private const TRIGGER = 3;

    private const CALM = 1;

    private const HOURS = 24;

    /** Casos guardados no aviso. */
    private const KEEP = 20;

    public static function check(SupervisionReview $review, string $agentId): void
    {
        try {
            self::evaluate($review, $agentId);
        } catch (Throwable $e) {
            Log::warning('equipe.alerta_delirio', ['erro' => $e->getMessage()]); // aviso nunca atrapalha a revisão
        }
    }

    private static function evaluate(SupervisionReview $review, string $agentId): void
    {
        $simulator = TeamSettings::simulator(app(TenantContext::class)->tenant());
        $tests = Conversation::query()->select('id')->where('conversation_key', 'like', Simulator::ACCOUNT.':%');
        if (! $simulator && ($review->test_chat_id !== null || (clone $tests)->whereKey($review->conversation_id)->exists())) {
            return;
        }
        $alerts = AgentAlert::query()->where('agent_id', $agentId)->where('kind', AgentAlert::DELIRIUM);
        $open = (clone $alerts)->whereNull('closed_at')->first();
        // Depois que a pessoa viu, só conta o que aconteceu dali em diante.
        $seen = (clone $alerts)->whereNotNull('closed_at')->where('closed_by', '!=', 'sistema')->max('closed_at');
        $since = now()->subHours(self::HOURS);
        $recent = SupervisionReview::query()->where('supervisor_id', $review->supervisor_id)->where('status', SupervisionReview::OK)->whereNotNull('error_types')
            ->where('created_at', '>=', TeamMetrics::sql($since))->when($seen !== null && $open === null, fn ($q) => $q->where('created_at', '>', $seen))
            ->when(! $simulator, fn ($q) => $q->whereNull('test_chat_id')->whereNotIn('conversation_id', $tests))
            ->where(fn ($q) => $q->where('test_agent_id', $agentId)->orWhereHas('execution.stepRecords', fn ($q) => $q->where('agent_id', $agentId)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::WINDOW)->get();
        $types = $recent->keyBy('id')->map(fn (SupervisionReview $r) => $r->deliriumOf($agentId))->filter();

        if ($open !== null) {
            if ($review->deliriumOf($agentId) !== [] && ! in_array($review->id, $open->review_ids ?? [], true)) {
                $open->update(['review_ids' => array_slice([...($open->review_ids ?? []), $review->id], -self::KEEP)]);
            }
            // Com uma correção à espera de decisão, o aviso fica: normalizar por acaso não resolve a causa.
            $waiting = $open->analyzing() || $open->proposals()->where('status', ManagementProposal::PENDING)->exists();
            if (! $waiting && $types->count() <= self::CALM && $recent->count() >= self::WINDOW / 2) {
                $open->update(['closed_at' => now(), 'closed_by' => 'sistema']);
            }

            return;
        }
        if ($types->count() < self::TRIGGER) {
            return;
        }
        $agent = Agent::query()->findOrFail($agentId);
        $labels = $types->flatten()->countBy()->sortDesc()->map(fn (int $n, string $type) => SupervisionReview::ERROR_TYPES[$type]." ($n)")->implode(', ');
        $id = (new AgentAlert)->newUniqueId();
        $created = AgentAlert::query()->insertOrIgnore([(new AgentAlert)->forceFill(['id' => $id, 'tenant_id' => $review->tenant_id, 'agent_id' => $agentId, 'kind' => AgentAlert::DELIRIUM,
            'text' => "{$agent->name} está com sinais de delírio: {$types->count()} das últimas {$recent->count()} respostas revisadas. O que aconteceu: $labels.",
            'review_id' => $review->id, 'review_ids' => array_reverse($types->keys()->all()), 'created_at' => now(), 'updated_at' => now()])->getAttributes()]);
        if ($created > 0) {
            DeliriumDoctor::request(AgentAlert::query()->findOrFail($id));
        }
    }
}
