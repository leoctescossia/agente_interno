<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Assistant\Models\AssistantMessage;
use App\Domain\Ai\Assistant\Models\AssistantThread;
use App\Domain\Ai\Assistant\PanelAssistant;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Panel\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\App\Concerns\PanelContext;
use App\Jobs\AssistantRunJob;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Assistente do painel (D-125): a pessoa (admin) pede mudanças em linguagem natural; o assistente
 * mexe nos rascunhos e pede confirmação para publicar ou ativar.
 */
final class AssistantController
{
    use PanelContext;

    public function __construct(
        private readonly AgentService $agents,
        private readonly WorkflowService $workflows,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    public function index(Request $request, ?string $thread = null): Response
    {
        $user = $this->ensureAdminUser($request);
        $threads = AssistantThread::query()->where('user_id', $user->id)->orderByDesc('updated_at')->limit(40)->get();
        $selected = $thread !== null ? $threads->firstWhere('id', $thread) ?? abort(404) : null;
        $default = PanelAssistant::defaultModel();

        return Inertia::render('Assistant/Index', [
            'threads' => $threads->map(fn (AssistantThread $t) => ['id' => $t->id, 'title' => $t->title, 'status' => $t->status, 'updatedAt' => $t->updated_at->toIso8601String()])->values(),
            'selected' => $selected !== null ? $this->state($selected) : null,
            'models' => ProviderModel::query()->with('connection')->where('enabled', true)->orderBy('label')->get()
                ->filter(fn (ProviderModel $m) => $m->caps()->tools)
                ->map(fn (ProviderModel $m) => ['id' => $m->id, 'label' => $m->label, 'connection' => $m->connection->name, 'plan' => $m->connection->type->isLocalCli()])->values(),
            'defaultModelId' => $default?->id,
        ]);
    }

    /** Mensagem da pessoa: cria a conversa se preciso e põe o assistente para trabalhar. */
    public function send(Request $request): JsonResponse
    {
        $user = $this->ensureAdminUser($request);
        $data = $request->validate([
            'thread_id' => ['nullable', 'string'],
            'text' => ['required', 'string', 'max:20000'],
            'model_id' => ['nullable', 'string', Rule::exists('provider_models', 'id')->where('tenant_id', $this->tenants->id())->where('enabled', true)],
        ]);
        [$thread, $message] = DB::transaction(function () use ($data, $user): array {
            $thread = isset($data['thread_id'])
                ? AssistantThread::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail((string) $data['thread_id'])
                : AssistantThread::create(['user_id' => $user->id, 'title' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $data['text'])), 0, 80),
                    'provider_model_id' => $data['model_id'] ?? PanelAssistant::defaultModel()?->id]);
            if ($thread->status === AssistantThread::WORKING) {
                throw ValidationException::withMessages(['text' => 'O assistente ainda está trabalhando na mensagem anterior.']);
            }
            if (isset($data['model_id'])) {
                $thread->provider_model_id = $data['model_id'];
            }
            $message = AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'user', 'text' => $data['text']]);
            $thread->forceFill(['status' => AssistantThread::WORKING, 'error' => null])->touch();

            return [$thread, $message];
        });
        AssistantRunJob::dispatch($thread->tenant_id, $thread->id, $user->id, $message->id);

        return response()->json($this->state($thread->fresh() ?? $thread));
    }

    /** Estado da conversa (a tela consulta enquanto o assistente trabalha). */
    public function show(Request $request, string $thread): JsonResponse
    {
        $user = $this->ensureAdminUser($request);

        return response()->json($this->state(AssistantThread::query()->where('user_id', $user->id)->findOrFail($thread)));
    }

    /** Botão Parar: interrompe o que o assistente está fazendo. */
    public function stop(Request $request, string $thread): JsonResponse
    {
        $user = $this->ensureAdminUser($request);
        $model = AssistantThread::query()->where('user_id', $user->id)->findOrFail($thread);
        PanelAssistant::stop($model);

        return response()->json($this->state($model->fresh() ?? $model));
    }

    public function destroy(Request $request, string $thread): JsonResponse
    {
        $user = $this->ensureAdminUser($request);
        AssistantThread::query()->where('user_id', $user->id)->findOrFail($thread)->delete();

        return response()->json(['ok' => true]);
    }

    /** A pessoa confirma ou descarta uma publicação pedida pelo assistente. */
    public function decide(Request $request, string $message, string $decision): JsonResponse
    {
        $user = $this->ensureAdminUser($request);
        abort_unless(in_array($decision, ['confirmar', 'descartar'], true), 404);
        $model = AssistantMessage::query()->with('thread')->findOrFail($message);
        abort_unless($model->thread->user_id === $user->id && $model->action !== null, 404);
        $action = $model->action;
        if (($action['status'] ?? null) !== 'pendente') {
            throw ValidationException::withMessages(['action' => 'Esta ação já foi decidida.']);
        }
        if ($decision === 'descartar') {
            $action = [...$action, 'status' => 'descartada'];
        } else {
            try {
                $action = [...$action, 'status' => 'feita', 'resultado' => $this->execute($action, $user)];
            } catch (ValidationException $e) {
                $action = [...$action, 'status' => 'falhou', 'resultado' => implode(' ', array_merge(...array_values($e->errors())))];
            }
        }
        $model->forceFill(['action' => $action])->save();
        $model->thread->touch();

        return response()->json($this->state($model->thread));
    }

    /**
     * @param  array<string, mixed>  $action
     *
     * @throws ValidationException
     */
    private function execute(array $action, User $user): string
    {
        $actor = AuditLogger::actor($user);
        if ($action['tipo'] === 'publicar_agente') {
            $agent = Agent::query()->active()->where('key', (string) $action['alvo'])->first()
                ?? throw ValidationException::withMessages(['action' => 'O agente não existe mais.']);
            $version = $this->agents->publish($agent, $actor, 'Publicado pelo assistente do painel: '.($action['resumo'] ?? ''));
            $this->audit->log('publish_agent', $agent, after: ['version' => $version->version], reason: 'assistente', user: $user);

            return "{$agent->name} publicado na versão {$version->version}.";
        }
        $flow = Workflow::query()->with('publishedVersion')->whereNull('archived_at')->find((string) $action['alvo'])
            ?? throw ValidationException::withMessages(['action' => 'O fluxo não existe mais.']);
        $published = $flow->publishedVersion;
        $version = $published !== null && $flow->graph == $published->graph ? $published : $this->workflows->publish($flow, $actor, 'Publicado pelo assistente do painel: '.($action['resumo'] ?? ''));
        $this->audit->log('publish_workflow', $flow, after: ['version' => $version->label()], reason: 'assistente', user: $user);
        if ($action['tipo'] === 'ativar_fluxo') {
            $this->workflows->activate($flow->fresh() ?? $flow);
            $this->audit->log('activate_workflow', $flow, reason: 'assistente', user: $user);

            return "{$flow->name} publicado ({$version->label()}) e ativo.";
        }

        return "{$flow->name} publicado ({$version->label()}).";
    }

    /** @return array<string, mixed> */
    private function state(AssistantThread $thread): array
    {
        return [
            'id' => $thread->id,
            'title' => $thread->title,
            'status' => $thread->status,
            'error' => $thread->error,
            'modelId' => $thread->provider_model_id,
            'costMicros' => $thread->cost_micros,
            'messages' => AssistantMessage::query()->where('thread_id', $thread->id)->orderBy('created_at')->orderBy('id')->get()->map(fn (AssistantMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'text' => $m->role === 'tool' ? mb_substr((string) $m->text, 0, 4000) : $m->text,
                'toolCalls' => $m->tool_calls,
                'toolName' => $m->tool_name,
                'toolCallId' => $m->tool_call_id,
                'isError' => $m->is_error,
                'action' => $m->action,
                'createdAt' => $m->created_at->toIso8601String(),
            ])->values(),
        ];
    }

    private function ensureAdminUser(Request $request): User
    {
        $this->ensureAdmin($request);

        return $this->user($request);
    }
}
