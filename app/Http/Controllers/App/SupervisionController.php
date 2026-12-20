<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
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

    public function __construct(private readonly AuditLogger $audit) {}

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
            'errorTypes' => array_values(array_unique(array_map(fn (array $e) => SupervisionReview::ERROR_TYPES[$e['tipo']] ?? $e['tipo'], $r->verdict === 'ok' ? [] : ($r->error_types ?? [])))),
            'correction' => $r->correction,
            'correctionStatus' => $r->correction_status,
            'originalReply' => $r->original_reply,
            'editedBy' => $r->edited_by !== null ? str_replace('painel:', '', $r->edited_by) : null,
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
                'editedBy' => $f->edited_by !== null ? str_replace('painel:', '', $f->edited_by) : null,
                'agent' => self::agent($f->agent),
            ])->values(),
        ];
    }

    /** D-141: um admin corrige a avaliação de uma revisão (ex.: "grave" que não era grave). */
    public function updateReview(Request $request, string $review): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);
        $item = SupervisionReview::query()->where('status', SupervisionReview::OK)->findOrFail($review);
        $data = $request->validate([
            'verdict' => ['required', Rule::in(SupervisionReview::VERDICTS)],
            'score' => ['required', 'integer', 'min:0', 'max:10'],
            'summary' => ['required', 'string', 'max:2000'],
        ]);
        $before = $item->only(['verdict', 'score', 'summary']);
        $item->forceFill([...$data, 'summary' => trim($data['summary']), 'edited_by' => AuditLogger::actor($this->user($request)), 'edited_at' => now()])->save();
        $this->audit->log('edit_supervision_review', $item, $before, $item->only(['verdict', 'score', 'summary']));

        return $request->wantsJson() ? response()->json(['review' => self::present($item->load(['supervisor', 'feedbacks.agent']))]) : back()->with('status', 'Revisão editada.');
    }

    /**
     * D-141: um admin corrige um retorno (texto e tipo). Virar elogio tira do contexto do agente;
     * virar bronca ou sugestão volta a valer.
     */
    public function updateFeedback(Request $request, string $feedback): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);
        $item = AgentFeedback::query()->with('agent')->findOrFail($feedback);
        $data = $request->validate([
            'kind' => ['required', Rule::in(AgentFeedback::KINDS)],
            'text' => ['required', 'string', 'max:2000'],
        ]);
        $before = $item->only(['kind', 'text', 'active']);
        $guiding = in_array($data['kind'], AgentFeedback::GUIDING, true);
        $active = $guiding && ($item->active || ! in_array($item->kind, AgentFeedback::GUIDING, true));
        $item->forceFill(['kind' => $data['kind'], 'text' => trim($data['text']), 'active' => $active,
            'edited_by' => AuditLogger::actor($this->user($request)), 'edited_at' => now()])->save();
        $this->audit->log('edit_agent_feedback', $item->agent, $before, $item->only(['kind', 'text', 'active']));

        return $request->wantsJson()
            ? response()->json(['feedback' => ['id' => $item->id, 'kind' => $item->kind, 'text' => $item->text, 'active' => $item->active, 'editedBy' => str_replace('painel:', '', (string) $item->edited_by)]])
            : back()->with('status', 'Retorno editado.');
    }

    /** @return array<string, mixed> */
    private static function agent(Agent $a): array
    {
        return ['id' => $a->id, 'key' => $a->key, 'name' => $a->name, 'role' => $a->role, 'shape' => $a->avatar_shape, 'color' => $a->avatar_color];
    }
}
