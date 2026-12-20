<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Management\ProposalService;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\LineDiff;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela "Gestão" (D-121): propostas dos gerentes para aprovar ou recusar e os relatórios da operação.
 * Ver: todos do painel. Decidir: só admin.
 */
final class ManagementController
{
    use PanelContext;

    public function __construct(private readonly ProposalService $proposals, private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'aba' => ['nullable', Rule::in(['propostas', 'relatorios'])],
            'status' => ['nullable', Rule::in([ManagementProposal::PENDING, ManagementProposal::APPLIED, ManagementProposal::ACCEPTED, ManagementProposal::REJECTED, ManagementProposal::STALE])],
        ]);
        $status = $filters['status'] ?? ManagementProposal::PENDING;

        return Inertia::render('Management/Index', [
            'tab' => $filters['aba'] ?? 'propostas',
            'status' => $status,
            'pendingCount' => ManagementProposal::query()->where('status', ManagementProposal::PENDING)->count(),
            'proposals' => ManagementProposal::query()->where('status', $status)->with(['manager', 'targetAgent'])
                ->orderByDesc('created_at')->limit(50)->get()->map(fn (ManagementProposal $p) => self::present($p))->values(),
            'reports' => ManagementReport::query()->with(['manager', 'focusAgent'])->withCount('proposals')->orderByDesc('created_at')->limit(30)->get()
                ->map(fn (ManagementReport $r) => [
                    'id' => $r->id,
                    'trigger' => $r->trigger,
                    'status' => $r->status,
                    'content' => $r->content,
                    'error' => $r->error,
                    'stats' => $r->stats,
                    'focus' => $r->focusAgent?->name,
                    'proposals' => $r->proposals_count,
                    'periodStart' => $r->period_start->toIso8601String(),
                    'periodEnd' => $r->period_end->toIso8601String(),
                    'modelLabel' => $r->model_label,
                    'costMicros' => $r->cost_micros,
                    'createdAt' => $r->created_at->toIso8601String(),
                    'manager' => self::agent($r->manager),
                ])->values(),
            'managers' => Agent::query()->active()->where('kind', Agent::KIND_SUPERVISION)->whereNotNull('published_version_id')->with('publishedVersion')->orderBy('name')->get()
                ->filter(fn (Agent $a) => in_array(Agent::supervisionSettings($a->publishedVersion->settings ?? [])['nivel'], [Agent::LEVEL_MANAGER, Agent::LEVEL_MODEL_EXPERT], true))
                ->map(fn (Agent $a) => self::agent($a))->values(),
            'canDecide' => $this->user($request)->isAdmin(),
        ]);
    }

    public function approve(Request $request, string $proposal): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = ManagementProposal::query()->with('manager')->findOrFail($proposal);
        $data = $request->validate([
            'prompt' => ['nullable', 'string', 'max:60000'],
            'title' => ['nullable', 'string', 'max:200'],
            'content' => ['nullable', 'string', 'max:'.(int) config('ane.knowledge.max_document_chars')],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $edits = array_filter(['prompt' => $data['prompt'] ?? null, 'title' => $data['title'] ?? null, 'content' => $data['content'] ?? null], fn ($v) => is_string($v) && trim($v) !== '');
        $result = $this->proposals->approve($model, AuditLogger::actor($this->user($request)), $edits, $data['note'] ?? null);
        $this->audit->log('approve_management_proposal', $result, after: ['kind' => $result->kind, 'status' => $result->status, 'edited' => array_keys($edits)]);

        $message = (string) ($result->result['mensagem'] ?? 'Proposta decidida.');

        return back()->with($result->status === ManagementProposal::STALE ? 'error' : 'status', $result->status === ManagementProposal::STALE ? "Proposta obsoleta: $message" : $message);
    }

    public function reject(Request $request, string $proposal): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = ManagementProposal::query()->findOrFail($proposal);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $this->proposals->reject($model, AuditLogger::actor($this->user($request)), $data['note'] ?? null);
        $this->audit->log('reject_management_proposal', $model, after: ['kind' => $model->kind]);

        return back()->with('status', 'Proposta recusada. Quem propôs vê o motivo nas próximas análises.');
    }

    /** @return array<string, mixed> */
    public static function present(ManagementProposal $p): array
    {
        $diff = null;
        if ($p->kind === ManagementProposal::PROMPT && is_string($p->before['prompt'] ?? null)) {
            $diff = LineDiff::compute((string) $p->before['prompt'], (string) $p->payload['prompt']);
        }

        return [
            'id' => $p->id,
            'kind' => $p->kind,
            'status' => $p->status,
            'title' => $p->title,
            'rationale' => $p->rationale,
            'payload' => $p->payload,
            'before' => $p->before,
            'diff' => $diff,
            'result' => $p->result,
            'decidedBy' => $p->decided_by !== null ? str_replace('painel:', '', $p->decided_by) : null,
            'decidedAt' => $p->decided_at?->toIso8601String(),
            'decisionNote' => $p->decision_note,
            'reportId' => $p->report_id,
            'alertId' => $p->alert_id,
            'createdAt' => $p->created_at->toIso8601String(),
            'manager' => self::agent($p->manager),
            'target' => $p->targetAgent !== null ? self::agent($p->targetAgent) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function agent(Agent $a): array
    {
        return ['id' => $a->id, 'key' => $a->key, 'name' => $a->name, 'role' => $a->role, 'shape' => $a->avatar_shape, 'color' => $a->avatar_color];
    }
}
