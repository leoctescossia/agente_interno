<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela "Supervisão" (D-120): o que os supervisores e gerentes acharam dos atendimentos, os retornos
 * que deram a cada agente e as correções enviadas aos clientes.
 */
final class SupervisionController
{
    use PanelContext;

    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'avaliacao' => ['nullable', Rule::in(SupervisionReview::VERDICTS)],
            'supervisor' => ['nullable', 'uuid'],
            'agente' => ['nullable', 'uuid'],
        ]);

        $query = SupervisionReview::query()->with(['supervisor', 'feedbacks.agent'])->orderByDesc('created_at');
        if (($filters['avaliacao'] ?? null) !== null) {
            $query->where('verdict', $filters['avaliacao']);
        }
        if (($filters['supervisor'] ?? null) !== null) {
            $query->where('supervisor_id', $filters['supervisor']);
        }
        if (($filters['agente'] ?? null) !== null) {
            $query->whereHas('feedbacks', fn ($q) => $q->where('agent_id', $filters['agente']));
        }
        $since = now()->subDays(7);

        return Inertia::render('Supervision/Index', [
            'reviews' => $query->limit(self::PER_PAGE)->get()->map(fn (SupervisionReview $r) => self::present($r))->values(),
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'supervisors' => Agent::query()->active()->where('kind', Agent::KIND_SUPERVISION)->orderBy('name')->get()->map(fn (Agent $a) => self::agent($a))->values(),
            'agents' => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->orderBy('name')->get()->map(fn (Agent $a) => self::agent($a))->values(),
            'stats' => [
                'reviews' => SupervisionReview::query()->where('created_at', '>=', $since)->where('status', SupervisionReview::OK)->count(),
                'grave' => SupervisionReview::query()->where('created_at', '>=', $since)->where('verdict', 'grave')->count(),
                'corrections' => SupervisionReview::query()->where('created_at', '>=', $since)->where('correction_status', SupervisionReview::CORRECTION_SENT)->count(),
                'avgScore' => ($avg = SupervisionReview::query()->where('created_at', '>=', $since)->whereNotNull('score')->avg('score')) !== null ? round((float) $avg, 1) : null,
                'broncas' => AgentFeedback::query()->where('created_at', '>=', $since)->where('kind', 'bronca')->count(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(SupervisionReview $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'verdict' => $r->verdict,
            'score' => $r->score,
            'summary' => $r->summary,
            'correction' => $r->correction,
            'correctionStatus' => $r->correction_status,
            'error' => $r->error,
            'executionId' => $r->execution_id,
            'testAgentId' => $r->test_agent_id,
            'modelLabel' => $r->model_label,
            'costMicros' => $r->cost_micros,
            'latencyMs' => $r->latency_ms,
            'createdAt' => $r->created_at->toIso8601String(),
            'supervisor' => self::agent($r->supervisor),
            'feedbacks' => $r->feedbacks->map(fn (AgentFeedback $f) => [
                'id' => $f->id,
                'kind' => $f->kind,
                'text' => $f->text,
                'active' => $f->active,
                'agent' => self::agent($f->agent),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private static function agent(Agent $a): array
    {
        return ['id' => $a->id, 'key' => $a->key, 'name' => $a->name, 'role' => $a->role, 'shape' => $a->avatar_shape, 'color' => $a->avatar_color];
    }
}
