<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionEvent;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Panel\DryRunner;
use App\Domain\Panel\ExecutionFiles;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela "Execuções" (fase E): lista das execuções do grafo (ao vivo pelo canal do tenant) e o detalhe
 * de cada uma no estilo de chat entre agentes: raciocínio, menções (@consulta), passagens de vez,
 * ferramentas, etapa e custo por passo, com o caminho percorrido no grafo. Reexecução em dry-run.
 */
final class ExecutionController
{
    private const PER_PAGE = 40;

    /** Execuções recentes do fluxo mostradas no editor. */
    public const PER_WORKFLOW = 20;

    public function __construct(private readonly TenantContext $tenants) {}

    public function index(Request $request, ?string $execution = null): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([Execution::RUNNING, Execution::OK, Execution::NO_REPLY, Execution::FAILED, Execution::DISCARDED])],
            'agente' => ['nullable', 'string', 'max:60'],
            'fluxo' => ['nullable', 'uuid'],
            'teste' => ['nullable', 'boolean'],
        ]);

        $query = Execution::query()->with(['workflowVersion.workflow', 'conversation'])->orderByDesc('started_at');
        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        if (($filters['agente'] ?? null) !== null) {
            $query->where('final_agent_key', $filters['agente']);
        }
        if (($filters['fluxo'] ?? null) !== null) {
            $query->whereIn('workflow_version_id', WorkflowVersion::query()->where('workflow_id', $filters['fluxo'])->select('id'));
        }
        if (array_key_exists('teste', $filters) && $filters['teste'] !== null) {
            $query->where('dry_run', (bool) $filters['teste']);
        }
        $page = $query->limit(self::PER_PAGE)->get();

        $selected = null;
        if ($execution !== null) {
            $selected = Execution::query()->with(['workflowVersion.workflow', 'conversation'])->findOrFail($execution);
        }

        return Inertia::render('Executions/Index', [
            'executions' => $page->map(fn (Execution $e) => self::summary($e))->values(),
            'selected' => $selected !== null ? $this->detail($selected, $this->user($request)) : null,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'workflows' => Workflow::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'agents' => $this->agents(),
            'tenantId' => $this->tenants->tenant()->id,
            'canRerun' => $this->user($request)->canOperate(),
            'unrun' => $this->unrun(),
        ]);
    }

    /** Reexecuta o turno da execução em dry-run (versão atual do fluxo ou a mesma da execução). */
    public function rerun(Request $request, string $execution, DryRunner $runner): RedirectResponse
    {
        abort_unless($this->user($request)->canOperate(), 403);
        $model = Execution::query()->findOrFail($execution);
        $data = $request->validate(['versao' => ['nullable', 'uuid']]);

        $turn = $model->turn_id !== null ? Turn::query()->find($model->turn_id) : null;
        if ($turn !== null && $turn->dry_run && $turn->dry_run_of !== null) {
            $turn = Turn::query()->find($turn->dry_run_of);
        }
        if ($turn === null || $turn->status !== TurnStatus::Committed) {
            return back()->with('error', 'Só dá para reexecutar turnos confirmados.');
        }
        $versionId = $data['versao'] ?? $model->workflow_version_id;
        $version = is_string($versionId) ? WorkflowVersion::query()->whereKey($versionId)->first() : null;
        if ($version === null) {
            return back()->with('error', 'Escolha uma versão publicada do fluxo.');
        }

        $dry = $runner->start($turn, $version, $this->user($request));

        return back()->with('status', 'Reexecução em teste iniciada com '.$version->label().'. Ela aparece na lista em instantes.')
            ->with('result', ['dry_turn_id' => $dry->id]);
    }

    /**
     * Mensagens de clientes dos últimos 7 dias que falharam antes de rodar qualquer fluxo
     * (ex.: nenhum fluxo ativo). Não viram execução, mas precisam aparecer no histórico.
     *
     * @return list<array<string, mixed>>
     */
    private function unrun(): array
    {
        $turns = Turn::query()->with('conversation')->where('dry_run', false)->whereNotNull('error')
            ->where('created_at', '>=', now()->subDays(7))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('executions')->whereColumn('executions.turn_id', 'turns.id'))
            ->orderByDesc('created_at')->limit(20)->get();
        $texts = Message::query()->whereIn('turn_id', $turns->pluck('id'))->where('direction', Message::DIRECTION_IN)
            ->orderBy('seq')->get()->groupBy('turn_id');

        return array_values($turns->map(fn (Turn $t) => [
            'id' => $t->id,
            'conversationId' => $t->conversation_id,
            'conversationKey' => $t->conversation->conversation_key,
            'error' => (string) $t->error,
            'text' => mb_substr(trim((string) ($texts[$t->id] ?? collect())->map(fn (Message $m) => (string) $m->content)->implode(' ')), 0, 140),
            'at' => $t->created_at->toIso8601String(),
        ])->all());
    }

    /** @return array<string, mixed> */
    public static function summary(Execution $e): array
    {
        $version = $e->workflowVersion;

        return [
            'id' => $e->id,
            'status' => $e->status,
            'dryRun' => $e->dry_run,
            'workflow' => $version !== null ? $version->label() : null,
            'conversationKey' => $e->conversation?->conversation_key,
            'etapa' => $e->etapa,
            'agent' => $e->final_agent_key,
            'steps' => $e->steps,
            'transfers' => $e->transfers,
            'costMicros' => $e->cost_micros,
            'durationMs' => $e->duration_ms,
            'error' => $e->error,
            'preview' => self::preview($e),
            'version' => $version?->version,
            'startedAt' => $e->started_at->toIso8601String(),
        ];
    }

    private static function preview(Execution $e): ?string
    {
        $messages = (array) ($e->output['mensagens'] ?? []);
        $first = $messages[0] ?? null;

        return is_string($first) ? mb_substr($first, 0, 140) : null;
    }

    /** @return array<string, mixed> */
    private function detail(Execution $e, User $user): array
    {
        $turnId = $e->turn_id;
        $turn = $turnId !== null ? Turn::query()->find($turnId) : null;
        $sourceTurn = $turn !== null && $turn->dry_run ? $turn->dry_run_of : $turnId;
        $incoming = $sourceTurn !== null
            ? Message::query()->where('turn_id', $sourceTurn)->where('direction', Message::DIRECTION_IN)->orderBy('seq')->get()
                ->map(fn (Message $m) => ['id' => $m->id, 'text' => (string) $m->content, 'at' => $m->received_at->toIso8601String()])->values()
            : collect();

        $summary = self::summary($e);
        $summary['stepCount'] = $summary['steps'];
        unset($summary['steps']);

        return [
            ...$summary,
            'finishedAt' => $e->finished_at?->toIso8601String(),
            'graph' => $e->workflowVersion?->graph,
            'workflowId' => $e->workflowVersion?->workflow_id,
            'workflowVersionId' => $e->workflow_version_id,
            'currentVersionId' => $e->workflowVersion?->workflow?->published_version_id,
            'output' => $e->output,
            'incoming' => $incoming,
            'files' => ExecutionFiles::of($e, $sourceTurn, $user),
            'steps' => ExecutionStep::query()->where('execution_id', $e->id)->orderBy('seq')->get()->map(fn (ExecutionStep $s) => [
                'id' => $s->id,
                'seq' => $s->seq,
                'nodeId' => $s->node_id,
                'nodeType' => $s->node_type,
                'kind' => $s->kind,
                'agentId' => $s->agent_id,
                'status' => $s->status,
                'input' => $s->input,
                'output' => $s->output,
                'reasoning' => $s->reasoning,
                'toolCalls' => $s->tool_calls,
                'inputTokens' => $s->input_tokens,
                'outputTokens' => $s->output_tokens,
                'costMicros' => $s->cost_micros,
                'latencyMs' => $s->latency_ms,
                'error' => $s->error,
                'startedAt' => $s->started_at->toIso8601String(),
            ])->values(),
            'reviews' => SupervisionReview::query()->where('execution_id', $e->id)->with(['supervisor', 'feedbacks.agent'])->orderBy('created_at')->get()
                ->map(fn (SupervisionReview $r) => SupervisionController::present($r))->values(),
            'events' => ExecutionEvent::query()->where('execution_id', $e->id)->orderBy('seq')->get()->map(fn (ExecutionEvent $ev) => [
                'seq' => $ev->seq,
                'type' => $ev->type,
                'payload' => $ev->payload,
                'at' => $ev->created_at->toIso8601String(),
            ])->values(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function agents(): array
    {
        return Agent::query()->get()->map(fn (Agent $a) => [
            'id' => $a->id,
            'key' => $a->key,
            'name' => $a->name,
            'shape' => $a->avatar_shape,
            'color' => $a->avatar_color,
        ])->values()->all();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
