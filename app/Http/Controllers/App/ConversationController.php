<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Knowledge\Tools\ToolCall;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\ConversationCosts;
use App\Domain\Panel\DryRunner;
use App\Domain\Panel\PiiMasker;
use App\Domain\Panel\StateEditor;
use App\Http\Controllers\App\Concerns\PanelContext;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Tela "Conversas" (fase F): lista com filtros e detalhe com linha do tempo, estado (edição auditada),
 * turnos (dry-run), execuções, mídia, chamadas ao modelo, ferramentas, entregas e alterações do estado.
 * Dados pessoais saem mascarados; revelar exige permissão e motivo (auditado) e vale por 15 minutos
 * para aquela conversa, nesta sessão.
 */
final class ConversationController
{
    use PanelContext;

    private const REVEAL_MINUTES = 15;

    public function __construct(
        private readonly StateRepository $states,
        private readonly StateEditor $editor,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::enum(ConversationStatus::class)],
            'etapa' => ['nullable', 'string', 'max:60'],
            'erro' => ['nullable', 'boolean'],
            'simulador' => ['nullable', 'boolean'],
        ]);

        $query = Conversation::query()->with('stateRecord')->orderByDesc('updated_at');
        if (($filters['q'] ?? null) !== null) {
            $query->where('conversation_key', 'ilike', '%'.addcslashes($filters['q'], '%_\\').'%');
        }
        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        if (($filters['etapa'] ?? null) !== null) {
            $query->whereHas('stateRecord', fn (Builder $q) => $q->where('etapa', $filters['etapa']));
        }
        if ((bool) ($filters['erro'] ?? false)) {
            $query->where(fn (Builder $q) => $q->where('status', ConversationStatus::Erro)
                ->orWhereHas('turns', fn (Builder $t) => $t->whereNotNull('error')->where('dry_run', false)));
        }
        if (array_key_exists('simulador', $filters) && $filters['simulador'] !== null) {
            $filters['simulador']
                ? $query->where('conversation_key', 'like', 'simulador:%')
                : $query->where('conversation_key', 'not like', 'simulador:%');
        }
        $page = $query->paginate(40)->withQueryString();

        $costs = ConversationCosts::totals(array_values(array_map(fn (Conversation $c) => $c->id, $page->items())));

        return Inertia::render('Conversations/Index', [
            'conversations' => [
                'data' => collect($page->items())->map(fn (Conversation $c) => [
                    'id' => $c->id,
                    'key' => $c->conversation_key,
                    'status' => $c->status->value,
                    'etapa' => $c->stateRecord?->etapa,
                    'costMicros' => $costs[$c->id] ?? 0,
                    'lastInboundAt' => $c->last_inbound_at?->toIso8601String(),
                    'shadow' => $c->shadow,
                ])->values(),
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
                'total' => $page->total(),
            ],
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'stages' => ConversationStateRecord::query()->whereNotNull('etapa')->distinct()->orderBy('etapa')->pluck('etapa'),
            'statuses' => array_values(array_map(fn (ConversationStatus $s) => $s->value, array_filter(ConversationStatus::cases(), fn ($s) => $s !== ConversationStatus::Humano))),
        ]);
    }

    public function show(Request $request, string $conversation): Response
    {
        $model = Conversation::query()->with('apiClient')->findOrFail($conversation);
        $user = $this->user($request);
        $revealed = $this->revealed($request, $model);
        $state = $this->states->load($model);
        $graph = $this->editor->graphFor($model);
        $definitions = [];
        foreach ($graph?->fields() ?? [] as $field) {
            $definitions[$field['key']] = ['description' => $field['label'], 'x-pii' => $field['pii']];
        }

        $rows = [];
        foreach ($state->dados as $campo => $envelope) {
            $pii = PiiMasker::isPii($definitions, $campo);
            $value = $envelope['valor'] ?? null;
            $rows[] = [
                'campo' => $campo,
                'label' => $definitions[$campo]['description'] ?? $campo,
                'valor' => $pii && ! $revealed ? PiiMasker::value($value) : (is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE)),
                'pii' => $pii,
                'fonte' => $envelope['fonte'] ?? null,
                'confianca' => $envelope['confianca'] ?? null,
                'confirmadoEm' => $envelope['confirmado_em'] ?? null,
            ];
        }
        $core = $state->core;
        if (! $revealed) {
            unset($core['documentos']);
        }

        $versions = WorkflowVersion::query()->with('workflow')->orderByDesc('created_at')->limit(30)->get();

        return Inertia::render('Conversations/Show', [
            'conversation' => [
                'id' => $model->id,
                'key' => $model->conversation_key,
                'status' => $model->status->value,
                'etapa' => $state->etapa(),
                'agent' => $state->core['agente_responsavel'] ?? null,
                'lastInboundAt' => $model->last_inbound_at?->toIso8601String(),
                'lastOutboundAt' => $model->last_outbound_at?->toIso8601String(),
                'apiClient' => $model->apiClient?->name,
                'shadow' => $model->shadow,
                'createdAt' => $model->created_at->toIso8601String(),
            ],
            'revealed' => $revealed,
            'costs' => ConversationCosts::of($model->id),
            'timeline' => $this->timeline($model, $revealed, $user),
            'state' => [
                'version' => $state->version,
                'rows' => $rows,
                'core' => $core,
                'notes' => $state->core['notas'] ?? [],
                'fields' => array_map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type']], $graph?->fields() ?? []),
                'stages' => array_map(fn ($s) => ['key' => $s['key'], 'label' => $s['label'], 'color' => $s['color']], $graph?->stages() ?? []),
            ],
            'turns' => Turn::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(60)->get()->map(fn (Turn $t) => [
                'id' => $t->id,
                'status' => $t->status->value,
                'dryRun' => $t->dry_run,
                'dryRunOf' => $t->dry_run_of,
                'finished' => $t->finished_at !== null,
                'range' => $t->input_from_seq === $t->input_to_seq ? "#{$t->input_from_seq}" : "#{$t->input_from_seq}–#{$t->input_to_seq}",
                'etapa' => $t->decision['etapa'] ?? null,
                'agent' => $t->decision['agente'] ?? null,
                'executionId' => $t->decision['execution_id'] ?? null,
                'messages' => array_column((array) ($t->decision['messages'] ?? []), 'text'),
                'costMicros' => $t->cost_micros,
                'latencyMs' => $t->latency_ms,
                'error' => $t->error,
                'workflowVersionId' => $t->workflow_version_id,
                'createdAt' => $t->created_at->toIso8601String(),
            ])->values(),
            'executions' => Execution::query()->where('conversation_id', $model->id)->orderByDesc('started_at')->limit(40)->get()->map(fn (Execution $e) => [
                'id' => $e->id, 'status' => $e->status, 'dryRun' => $e->dry_run, 'agent' => $e->final_agent_key, 'etapa' => $e->etapa,
                'steps' => $e->steps, 'costMicros' => $e->cost_micros, 'startedAt' => $e->started_at->toIso8601String(),
            ])->values(),
            'media' => MediaAnalysis::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(40)->get()->map(fn (MediaAnalysis $m) => [
                'id' => $m->id,
                'page' => $m->page,
                'status' => $m->status,
                'classification' => $m->classification,
                'subtype' => trim(($m->document_subtype ?? '').' '.($m->side ?? '')),
                'confidence' => $m->classification_confidence,
                'problems' => $m->problems,
                'costMicros' => $m->cost_micros,
                'appliedAt' => $m->applied_at?->toIso8601String(),
                'fields' => $revealed ? $m->fields : PiiMasker::fields($m->fields ?? []),
                'validations' => $m->validations,
                'quality' => $m->quality,
                'createdAt' => $m->created_at->toIso8601String(),
            ])->values(),
            'llmCalls' => LlmCall::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(100)->get()->map(fn (LlmCall $c) => [
                'id' => $c->id, 'slot' => $c->slot, 'purpose' => $c->purpose, 'model' => $c->model,
                'inputTokens' => $c->input_tokens, 'cachedTokens' => $c->cached_tokens, 'outputTokens' => $c->output_tokens,
                'costMicros' => $c->cost_micros, 'latencyMs' => $c->latency_ms, 'status' => $c->status, 'error' => $c->error,
                'createdAt' => $c->created_at->toIso8601String(),
            ])->values(),
            'toolCalls' => ToolCall::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(100)->get()->map(fn (ToolCall $c) => [
                'id' => $c->id, 'tool' => $c->tool, 'status' => $c->status, 'cacheHit' => $c->cache_hit, 'latencyMs' => $c->latency_ms,
                'error' => $c->error, 'input' => $c->input, 'output' => $c->output, 'createdAt' => $c->created_at->toIso8601String(),
            ])->values(),
            'deliveries' => Delivery::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(50)->get()->map(fn (Delivery $d) => DeliveryController::row($d))->values(),
            'stateEvents' => StateEvent::query()->where('conversation_id', $model->id)->orderByDesc('created_at')->limit(150)->get()->map(fn (StateEvent $e) => [
                'id' => $e->id, 'path' => $e->path,
                'before' => $this->maskEvent($e->path, $e->before, $revealed), 'after' => $this->maskEvent($e->path, $e->after, $revealed),
                'accepted' => $e->accepted, 'origin' => $e->origin, 'reason' => $e->reason, 'actor' => $e->actor,
                'createdAt' => $e->created_at->toIso8601String(),
            ])->values(),
            'versions' => $versions->map(fn (WorkflowVersion $v) => ['id' => $v->id, 'label' => $v->label()])->values(),
            'can' => ['reveal' => $user->can_reveal_pii, 'operate' => $user->canOperate()],
        ]);
    }

    /** Revela os dados pessoais desta conversa por 15 minutos (motivo obrigatório, auditado). */
    public function reveal(Request $request, string $conversation): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($user->can_reveal_pii, 403);
        $model = Conversation::query()->findOrFail($conversation);
        if ($request->boolean('ocultar')) {
            $request->session()->forget($this->revealKey($model));

            return back();
        }
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $this->audit->log(AuditLogger::REVEAL_PII, $model, null, null, $reason);
        $request->session()->put($this->revealKey($model), now()->addMinutes(self::REVEAL_MINUTES)->getTimestamp());

        return back()->with('status', 'Dados pessoais revelados por '.self::REVEAL_MINUTES.' minutos (registrado na auditoria).');
    }

    public function editState(Request $request, string $conversation): RedirectResponse
    {
        $this->ensureOperator($request);
        $model = Conversation::query()->findOrFail($conversation);
        $data = $request->validate([
            'action' => ['required', Rule::in(['campo', 'apagar', 'etapa'])],
            'campo' => ['required_unless:action,etapa', 'nullable', 'string', 'max:60'],
            'valor' => ['required_if:action,campo', 'nullable', 'string', 'max:1000'],
            'fonte' => ['nullable', Rule::in([Fonte::Confirmado->value, Fonte::Externo->value])],
            'etapa' => ['required_if:action,etapa', 'nullable', 'string', 'max:60'],
            'reason' => ['required', 'string', 'max:200'],
        ]);
        try {
            match ((string) $data['action']) {
                'campo' => $this->editor->setField($model, (string) $data['campo'], (string) $data['valor'], Fonte::from($data['fonte'] ?? Fonte::Confirmado->value), $data['reason'], $this->user($request)),
                'apagar' => $this->editor->removeField($model, (string) $data['campo'], $data['reason'], $this->user($request)),
                'etapa' => $this->editor->setStep($model, (string) $data['etapa'], $data['reason'], $this->user($request)),
                default => null,
            };
        } catch (InvalidArgumentException $e) {
            return back()->with('error', 'Estado não alterado: '.$e->getMessage());
        }

        return back()->with('status', 'Estado atualizado (registrado na auditoria).');
    }

    public function dryRun(Request $request, string $conversation, string $turn, DryRunner $runner): RedirectResponse
    {
        $this->ensureOperator($request);
        $model = Turn::query()->where('conversation_id', $conversation)->findOrFail($turn);
        $versionId = $request->validate(['workflow_version_id' => ['required', 'uuid']])['workflow_version_id'];
        $version = WorkflowVersion::query()->whereKey($versionId)->firstOrFail();
        if ($model->dry_run || $model->status !== TurnStatus::Committed) {
            return back()->with('error', 'Só turnos confirmados podem ser reexecutados em teste.');
        }
        $runner->start($model, $version, $this->user($request));

        return back()->with('status', 'Dry-run iniciado com '.$version->label().'. O resultado aparece em Turnos e em Execuções.');
    }

    private function revealKey(Conversation $conversation): string
    {
        return 'pii_reveal.'.$conversation->id;
    }

    private function revealed(Request $request, Conversation $conversation): bool
    {
        $until = $request->session()->get($this->revealKey($conversation));

        return $this->user($request)->can_reveal_pii && is_int($until) && $until > now()->getTimestamp();
    }

    /** Campos de dados e registros pessoais do núcleo saem mascarados; etapa, notas etc. não são dados pessoais. */
    private function maskEvent(string $path, mixed $envelope, bool $revealed): ?string
    {
        if ($envelope === null) {
            return null;
        }
        $value = is_array($envelope) && array_key_exists('valor', $envelope) ? $envelope['valor'] : $envelope;
        if ($revealed || ! preg_match('/^(dados\.|core\.(documentos|cliente|contato))/', $path)) {
            return mb_strimwidth(is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE), 0, 200, '…');
        }

        return PiiMasker::value($value);
    }

    /** @return array<int, array<string, mixed>> */
    private function timeline(Conversation $conversation, bool $revealed, User $user): array
    {
        return Message::query()->where('conversation_id', $conversation->id)->with('attachments')
            ->orderBy('created_at')->orderBy('seq')->orderBy('part')->limit(500)->get()
            ->map(fn (Message $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'role' => $m->role,
                'text' => FlowImages::fromToken((string) $m->content) !== null ? '' : ($revealed ? (string) $m->content : PiiMasker::text((string) $m->content)),
                'image' => ($image = FlowImages::fromToken((string) $m->content)) !== null ? app(FlowImages::class)->url($image) : null,
                'seq' => $m->seq,
                'status' => $m->status?->value,
                'shadow' => $m->shadow,
                'turnId' => $m->turn_id,
                'at' => $m->created_at->toIso8601String(),
                'attachments' => $m->attachments->map(fn (MessageAttachment $a) => [
                    'id' => $a->id,
                    'kind' => $a->kind,
                    'mime' => $a->detected_mime ?? $a->declared_mime,
                    'status' => $a->status,
                    'problem' => $a->problem,
                    'previewUrl' => $a->storage_path !== null && $a->status !== 'purged' ? AttachmentPreviewController::signedUrl($a, $user) : null,
                ])->values()->all(),
            ])->values()->all();
    }
}
