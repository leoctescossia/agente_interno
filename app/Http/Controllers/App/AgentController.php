<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\AgentTester;
use App\Domain\Ai\Agents\AgentTools;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Agents\PromptGenerator;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Llm\LlmException;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\LineDiff;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela "Agentes" (fase C): lista no estilo de mensageiro, editor do rascunho, prompt gerado
 * por IA, versões publicadas com diff e teste rápido em chat.
 */
final class AgentController
{
    private const SHAPES = ['gota', 'circulo', 'quadrado', 'flor', 'nuvem', 'estrela', 'pilula', 'hexagono', 'triangulo'];

    public function __construct(
        private readonly AgentService $agents,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenants,
    ) {}

    public function index(Request $request, ?string $agent = null): Response
    {
        $list = Agent::query()->active()->with(['model.connection', 'publishedVersion'])->orderByDesc('favorite')->orderBy('name')->get();
        $selected = $agent !== null ? $list->firstWhere('id', $agent) : null;
        if ($agent !== null && $selected === null) {
            abort(404);
        }

        $compare = null;
        if ($selected !== null && is_string($request->query('comparar'))) {
            $version = AgentVersion::query()->where('agent_id', $selected->id)->find($request->query('comparar'));
            if ($version !== null) {
                $compare = ['version' => $version->version, 'lines' => LineDiff::compute($version->prompt, $selected->prompt)];
            }
        }

        return Inertia::render('Agents/Index', [
            'agents' => $list->map(fn (Agent $a) => [
                'id' => $a->id,
                'key' => $a->key,
                'kind' => $a->kind,
                'name' => $a->name,
                'role' => $a->role,
                'shape' => $a->avatar_shape,
                'color' => $a->avatar_color,
                'favorite' => $a->favorite,
                'published' => $a->published_version_id !== null,
                'modelLabel' => $a->model?->label,
                'updatedAt' => $a->updated_at->toIso8601String(),
            ])->values(),
            'selected' => $selected !== null ? $this->detail($selected) : null,
            'compare' => $compare,
            'models' => ProviderModel::query()->with('connection')->where('enabled', true)->orderBy('label')->get()->map(fn (ProviderModel $m) => [
                'id' => $m->id,
                'label' => $m->label,
                'model' => $m->model,
                'connection' => $m->connection->name,
                'capabilities' => Capabilities::fromArray($m->capabilities)->toArray(),
                'maxOutputTokens' => $m->max_output_tokens,
                'priced' => $m->hasPrice(),
            ])->values(),
            'tools' => array_map(fn ($key, $tool) => ['key' => $key, ...$tool], array_keys(AgentTools::CATALOG), AgentTools::CATALOG),
            'efforts' => ChatRequest::EFFORTS,
            'generatorModelId' => $this->tenant()->setting('agentes.modelo_gerador'),
            'canEdit' => $this->user($request)->isAdmin(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'role' => ['nullable', 'string', 'max:280'],
            'avatar_shape' => ['required', Rule::in(self::SHAPES)],
            'avatar_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'provider_model_id' => ['nullable', $this->enabledModelRule()],
            'instructions' => ['nullable', 'string', 'max:20000'],
            'kind' => ['nullable', Rule::in(Agent::KINDS)],
        ]);
        $kind = $data['kind'] ?? Agent::KIND_SERVICE;
        $agent = $this->agents->create([...$data, 'kind' => $kind, 'role' => $data['role'] ?? '', 'instructions' => $data['instructions'] ?? '',
            // Supervisor nasce supervisionando todos os agentes de atendimento, conferindo a base e podendo corrigir o cliente.
            ...($kind === Agent::KIND_SUPERVISION ? [
                'settings' => ['supervisiona' => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->pluck('id')->all(), 'amostragem' => 100, 'corrigir_cliente' => true],
                'tools' => ['base_conhecimento'],
            ] : [])]);
        $this->audit->log('create_agent', $agent, after: ['name' => $agent->name, 'key' => $agent->key]);

        return redirect($this->url($agent))->with('status', 'Agente criado. Gere o prompt a partir das instruções e publique.');
    }

    public function update(Request $request, string $agent): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'role' => ['sometimes', 'nullable', 'string', 'max:280'],
            'avatar_shape' => ['sometimes', Rule::in(self::SHAPES)],
            'avatar_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'favorite' => ['sometimes', 'boolean'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'prompt_mode' => ['sometimes', Rule::in([Agent::MODE_GENERATED, Agent::MODE_MANUAL])],
            'prompt' => ['sometimes', 'nullable', 'string', 'max:60000'],
            'provider_model_id' => ['sometimes', 'nullable', $this->enabledModelRule()],
            'fallback_model_id' => ['sometimes', 'nullable', $this->enabledModelRule(), 'different:provider_model_id'],
            'effort' => ['sometimes', 'nullable', Rule::in(ChatRequest::EFFORTS)],
            'show_reasoning' => ['sometimes', 'boolean'],
            'max_output_tokens' => ['sometimes', 'integer', 'min:256', 'max:128000'],
            'tools' => ['sometimes', 'array'],
            'tools.*' => ['string', Rule::in($model->isSupervisor() ? AgentTools::SUPERVISION : AgentTools::keys())],
            'supervision' => ['sometimes', 'array'],
            'supervision.supervisiona' => ['array'],
            'supervision.supervisiona.*' => ['string', Rule::exists('agents', 'id')->where('tenant_id', $this->tenants->id())->where('kind', Agent::KIND_SERVICE)->whereNull('archived_at')],
            'supervision.amostragem' => ['integer', 'min:1', 'max:100'],
            'supervision.corrigir_cliente' => ['boolean'],
        ]);
        if (isset($data['supervision'])) {
            abort_unless($model->isSupervisor(), 422);
            $data['settings'] = [...$model->settings, ...Agent::supervisionSettings([...Agent::supervisionSettings($model->settings), ...$data['supervision']])];
            unset($data['supervision']);
        }
        foreach (['role', 'instructions', 'prompt'] as $text) {
            if (array_key_exists($text, $data)) {
                $data[$text] = (string) ($data[$text] ?? '');
            }
        }
        if (isset($data['tools'])) {
            $data['tools'] = array_values(array_unique($data['tools']));
        }

        $before = $model->only(array_keys($data));
        $model->fill($data)->save();
        $changed = array_keys(array_filter($data, fn ($v, $k) => $before[$k] != $v, ARRAY_FILTER_USE_BOTH));
        if ($changed !== [] && $changed !== ['favorite']) {
            $this->audit->log('update_agent', $model, array_intersect_key($before, array_flip($changed)), $model->only($changed));
        }

        return back();
    }

    public function destroy(Request $request, string $agent): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $model->forceFill(['archived_at' => now(), 'favorite' => false])->save();
        $this->audit->log('archive_agent', $model, before: ['name' => $model->name]);

        return redirect($this->base())->with('status', "Agente {$model->name} arquivado.");
    }

    public function generate(Request $request, string $agent, PromptGenerator $generator, WorkflowRepository $workflows): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $data = $request->validate(['generator_model_id' => ['nullable', $this->enabledModelRule()]]);

        $generatorId = $data['generator_model_id'] ?? $this->tenant()->setting('agentes.modelo_gerador') ?? $model->provider_model_id;
        $generatorModel = is_string($generatorId) ? ProviderModel::query()->with('connection')->where('enabled', true)->find($generatorId) : null;
        if ($generatorModel === null) {
            throw ValidationException::withMessages(['generator_model_id' => 'Escolha o modelo que vai gerar o prompt.']);
        }
        if (isset($data['generator_model_id'])) {
            $this->rememberGenerator($data['generator_model_id']);
        }

        try {
            $context = $model->isSupervisor() ? $this->supervisionContext($model) : $workflows->agentContext($model);
            $prompt = $generator->generate($model, $generatorModel, AuditLogger::actor($this->user($request)), $context);
        } catch (LlmException $e) {
            return back()->with('error', 'Não foi possível gerar o prompt: '.$e->getMessage());
        }

        $before = $model->prompt;
        $model->forceFill(['prompt' => $prompt, 'prompt_mode' => Agent::MODE_GENERATED, 'prompt_outdated' => false])->save();
        $this->audit->log('generate_agent_prompt', $model, ['prompt' => $before], ['prompt' => $prompt]);

        return back()->with('status', "Prompt gerado com {$generatorModel->label}. Revise e publique.");
    }

    public function publish(Request $request, string $agent): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:500']]);
        $version = $this->agents->publish($model, AuditLogger::actor($this->user($request)), $data['notes'] ?? null);
        $this->audit->log('publish_agent', $model, after: ['version' => $version->version]);

        return back()->with('status', "Versão {$version->version} publicada.");
    }

    public function restore(Request $request, string $agent, string $version): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $target = AgentVersion::query()->where('agent_id', $model->id)->findOrFail($version);
        $this->agents->restoreToDraft($model, $target);
        $this->audit->log('restore_agent_version', $model, after: ['version' => $target->version]);

        return redirect($this->url($model))->with('status', "Versão {$target->version} copiada para o rascunho. Publique para voltar a usá-la.");
    }

    /** Teste rápido em chat (JSON): usa o rascunho. */
    public function test(Request $request, string $agent, AgentTester $tester): JsonResponse
    {
        $model = $this->find($agent);
        abort_unless($this->user($request)->canOperate(), 403);
        $data = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:40'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.text' => ['required', 'string', 'max:8000'],
        ]);
        /** @var list<array{role: 'user'|'assistant', text: string}> $history */
        $history = array_values($data['messages']);
        if ($history[count($history) - 1]['role'] !== 'user') {
            throw ValidationException::withMessages(['messages' => 'A última mensagem precisa ser do usuário.']);
        }

        try {
            $result = $tester->reply($model, $history);
        } catch (LlmException $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }

        return response()->json([
            'text' => $result->text,
            'reasoning' => $result->reasoning,
            'latencyMs' => $result->latencyMs,
            'costMicros' => $result->costMicros,
            'inputTokens' => $result->usage->input,
            'outputTokens' => $result->usage->output,
            'model' => $result->model,
        ]);
    }

    /** @return array<string, mixed> */
    private function detail(Agent $agent): array
    {
        $versions = AgentVersion::query()->where('agent_id', $agent->id)->with('model')->orderByDesc('version')->get();
        $feedbacks = AgentFeedback::query()
            ->where($agent->isSupervisor() ? 'from_agent_id' : 'agent_id', $agent->id)
            ->with(['fromAgent', 'agent', 'review'])->orderByDesc('created_at')->limit(40)->get();

        return [
            'id' => $agent->id,
            'key' => $agent->key,
            'kind' => $agent->kind,
            'supervision' => $agent->isSupervisor() ? Agent::supervisionSettings($agent->settings) : null,
            'feedbacks' => $feedbacks->map(fn (AgentFeedback $f) => [
                'id' => $f->id,
                'kind' => $f->kind,
                'text' => $f->text,
                'active' => $f->active,
                'from' => $f->fromAgent->name,
                'to' => $f->agent->name,
                'executionId' => $f->review?->execution_id,
                'createdAt' => $f->created_at->toIso8601String(),
            ])->values(),
            'name' => $agent->name,
            'role' => $agent->role,
            'shape' => $agent->avatar_shape,
            'color' => $agent->avatar_color,
            'favorite' => $agent->favorite,
            'instructions' => $agent->instructions,
            'promptMode' => $agent->prompt_mode,
            'prompt' => $agent->prompt,
            'providerModelId' => $agent->provider_model_id,
            'fallbackModelId' => $agent->fallback_model_id,
            'effort' => $agent->effort,
            'showReasoning' => $agent->show_reasoning,
            'maxOutputTokens' => $agent->max_output_tokens,
            'tools' => $agent->tools,
            'promptOutdated' => $agent->prompt_outdated,
            'unpublished' => $agent->hasUnpublishedChanges(),
            'publishedVersion' => $versions->firstWhere('id', $agent->published_version_id)?->version,
            'versions' => $versions->map(fn (AgentVersion $v) => [
                'id' => $v->id,
                'version' => $v->version,
                'createdAt' => $v->created_at->toIso8601String(),
                'publishedBy' => $v->published_by,
                'notes' => $v->notes,
                'modelLabel' => $v->model->label,
                'current' => $v->id === $agent->published_version_id,
            ])->values(),
        ];
    }

    /** Liga/desliga um retorno da supervisão (desligado não entra mais no contexto do agente). */
    public function toggleFeedback(Request $request, string $agent, string $feedback): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $item = AgentFeedback::query()->where(fn ($q) => $q->where('agent_id', $model->id)->orWhere('from_agent_id', $model->id))->findOrFail($feedback);
        $item->forceFill(['active' => ! $item->active, 'archived_by' => $item->active ? AuditLogger::actor($this->user($request)) : null])->save();
        $this->audit->log($item->active ? 'restore_agent_feedback' : 'archive_agent_feedback', $model, after: ['feedback' => $item->id]);

        return back()->with('status', $item->active ? 'Retorno reativado.' : 'Retorno arquivado: não entra mais no contexto do agente.');
    }

    /**
     * Contexto do gerador de prompt de um supervisor: os agentes que ele supervisiona.
     *
     * @return array<string, mixed>
     */
    private function supervisionContext(Agent $agent): array
    {
        $ids = Agent::supervisionSettings($agent->settings)['supervisiona'];

        return [
            'agentes_supervisionados' => Agent::query()->active()->whereIn('id', $ids)->orderBy('name')->get()
                ->map(fn (Agent $a) => ['nome' => $a->name, 'papel' => $a->role, 'instrucoes' => mb_substr($a->instructions, 0, 2000)])->values()->all(),
            'pode_corrigir_o_cliente' => Agent::supervisionSettings($agent->settings)['corrigir_cliente'],
        ];
    }

    private function enabledModelRule(): Exists
    {
        return Rule::exists('provider_models', 'id')->where('tenant_id', $this->tenants->id())->where('enabled', true);
    }

    private function rememberGenerator(string $modelId): void
    {
        $tenant = $this->tenant();
        $settings = $tenant->settings;
        data_set($settings, 'agentes.modelo_gerador', $modelId);
        $tenant->forceFill(['settings' => $settings])->save();
    }

    private function find(string $id): Agent
    {
        return Agent::query()->active()->findOrFail($id);
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($this->user($request)->isAdmin(), 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function tenant(): Tenant
    {
        return $this->tenants->tenant();
    }

    private function base(): string
    {
        return '/painel/'.$this->tenant()->slug.'/agentes';
    }

    private function url(Agent $agent): string
    {
        return $this->base().'/'.$agent->id;
    }
}
