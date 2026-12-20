<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Team\DeliriumContract;
use App\Domain\Ai\Team\DeliriumDoctor;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\PiiMasker;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Um aviso de delírio por dentro (D-152): os casos, a causa e as correções. Ver: todos; pedir análise: operador; decidir: admin. */
final class AgentAlertController
{
    use PanelContext;

    public function show(Request $request, string $alert): Response
    {
        $model = AgentAlert::query()->with('agent')->findOrFail($alert);
        $analysis = $model->analysis ?? [];
        $mask = fn (array $texts) => array_map(PiiMasker::text(...), $texts);
        $cases = [];
        foreach (DeliriumDoctor::cases($model) as $id => $case) {
            $explained = $analysis['casos'][$id] ?? null;
            $cases[] = [
                'id' => $id,
                'types' => $case['tipos'],
                'client' => $mask($case['cliente']),
                'reply' => $mask($case['resposta']),
                'replaced' => $case['trocada'],
                'correction' => $case['trocada'] ? $mask($case['review']->correction ?? []) : [],
                'summary' => $case['review']->summary,
                'said' => $explained['disse'] ?? null,
                'right' => $explained['correto'] ?? null,
                'version' => $case['versao'],
                'conversationId' => $case['review']->conversation_id,
                'at' => $case['review']->created_at->toIso8601String(),
            ];
        }
        $agent = $model->agent;

        return Inertia::render('Alerts/Show', [
            'alert' => [
                'id' => $model->id,
                'text' => $model->text,
                'at' => $model->created_at->toIso8601String(),
                'closedAt' => $model->closed_at?->toIso8601String(),
                'closedBy' => $model->closed_by !== null ? str_replace('painel:', '', $model->closed_by) : null,
                'status' => $model->shownStatus(),
                'diagnosis' => $analysis['diagnostico'] ?? null,
                'cause' => DeliriumContract::CAUSES[$analysis['causa'] ?? ''] ?? null,
                'error' => $model->shownStatus() !== AgentAlert::FAILED ? null : ($model->analysis_status === AgentAlert::FAILED ? ($analysis['erro'] ?? 'sem detalhe') : 'ela foi interrompida antes de terminar.'),
                'supervisor' => $analysis['supervisor'] ?? null,
                'version' => $analysis['versao'] ?? null,
                'discarded' => $analysis['descartadas'] ?? [],
                'modelLabel' => $model->model_label,
                'costMicros' => $model->cost_micros,
            ],
            'agent' => ['id' => $agent->id, 'key' => $agent->key, 'name' => $agent->name, 'role' => $agent->role, 'shape' => $agent->avatar_shape, 'color' => $agent->avatar_color],
            'cases' => $cases,
            'proposals' => $model->proposals()->with(['manager', 'targetAgent'])->orderByRaw("CASE status WHEN 'pendente' THEN 0 ELSE 1 END")->orderBy('created_at')->orderBy('id')->get()
                ->map(fn (ManagementProposal $p) => ManagementController::present($p))->values(),
            'canDecide' => $this->user($request)->isAdmin(),
        ]);
    }

    public function analyze(Request $request, AuditLogger $audit, string $alert): RedirectResponse
    {
        $this->ensureOperator($request);
        $model = AgentAlert::query()->findOrFail($alert);
        if (! DeliriumDoctor::request($model)) {
            return back()->with('error', $model->closed_at !== null ? 'Este aviso já foi fechado.' : 'A análise já está em andamento.');
        }
        $audit->log('analyze_agent_alert', $model, after: ['aviso' => $model->text]);

        return back()->with('status', 'Análise pedida. O resultado aparece aqui em cerca de um minuto.');
    }
}
