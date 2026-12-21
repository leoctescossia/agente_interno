<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\AgentTester;
use App\Domain\Ai\Agents\AgentTools;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentTestChat;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Agents\PromptGenerator;
use App\Domain\Ai\Agents\TestAttachments;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\PromptEdit;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Supervision\PromptEditor;
use App\Domain\Ai\Supervision\TestSupervision;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnCancellation;
use App\Domain\Llm\LlmException;
use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\LineDiff;
use App\Domain\Panel\Simulator;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\ManagerRunJob;
use App\Jobs\ModelExpertRunJob;
use App\Jobs\SuperviseTestChatJob;
use App\Jobs\SuperviseTurnJob;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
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

    public function index(Request $request, ?string $agent = null): Response|RedirectResponse
    {
        $list = Agent::query()->active()->with(['model.connection', 'publishedVersion'])->orderByDesc('favorite')->orderBy('name')->get();
        $selected = $agent !== null ? $list->firstWhere('id', $agent) : null;
        if ($agent !== null && $selected === null) {
            abort(404);
        }
        // Sem agente escolhido, abre o primeiro já no servidor: o redirecionamento feito pelo navegador
        // competia com o clique do usuário e deixava a tela sem responder.
        if ($agent === null && $list->isNotEmpty()) {
            $request->session()->reflash();   // mantém o aviso de "agente arquivado/criado" até a próxima tela

            return redirect($this->url($list->first()));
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
                'level' => $a->isSupervisor() ? Agent::supervisionSettings($a->settings)['nivel'] : null,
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
            'level' => ['nullable', Rule::in(Agent::LEVELS)],
        ]);
        $kind = $data['kind'] ?? Agent::KIND_SERVICE;
        $level = $kind === Agent::KIND_SUPERVISION ? ($data['level'] ?? Agent::LEVEL_SUPERVISOR) : null;
        $manager = $level === Agent::LEVEL_MANAGER;
        unset($data['level']);
        // Supervisor, gerente e especialista em modelos começam com as instruções recomendadas da função (editáveis).
        $instructions = trim((string) ($data['instructions'] ?? ''));
        if ($instructions === '' && $level !== null) {
            $instructions = trim((string) file_get_contents(resource_path('prompts/agentes.instrucoes_'.match ($level) {
                Agent::LEVEL_MANAGER => 'gerente', Agent::LEVEL_MODEL_EXPERT => 'especialista_modelos', default => 'supervisor',
            }.'.md')));
        }
        $agent = $this->agents->create([...$data, 'kind' => $kind, 'role' => $data['role'] ?? '', 'instructions' => $instructions,
            // Supervisor nasce supervisionando todos os agentes de atendimento, conferindo a base e podendo corrigir o cliente.
            // Gerente nasce cuidando de todos os supervisores, com todas as permissões (sempre com aprovação) e relatório diário.
            // Especialista em modelos nasce conferindo todos os agentes uma vez por dia e podendo propor trocas (D-161).
            ...($level === Agent::LEVEL_MODEL_EXPERT ? [
                'settings' => ['nivel' => Agent::LEVEL_MODEL_EXPERT, 'supervisiona' => [], 'relatorio' => 'diario', 'sugerir_modelo' => true],
                'tools' => [],
            ] : []),
            ...($level === Agent::LEVEL_MANAGER || $level === Agent::LEVEL_SUPERVISOR ? [
                'settings' => $manager
                    ? ['nivel' => Agent::LEVEL_MANAGER, 'supervisiona' => $this->supervisorIds(), 'permissoes' => Agent::DEFAULT_MANAGER_PERMISSIONS, 'relatorio' => 'diario', 'repeticao' => 3]
                    : ['nivel' => Agent::LEVEL_SUPERVISOR, 'supervisiona' => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->pluck('id')->all(), 'amostragem' => 100, 'corrigir_cliente' => true, 'sugerir_modelo' => true],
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
            'supervision.supervisiona.*' => ['string'],
            'supervision.amostragem' => ['integer', 'min:1', 'max:100'],
            'supervision.corrigir_cliente' => ['boolean'],
            'supervision.ajustar_atendente' => ['boolean'],
            'supervision.ajustes_por_dia' => ['integer', 'min:1', 'max:5'],
            'supervision.sugerir_modelo' => ['boolean'],
            'supervision.nivel' => [Rule::in(Agent::LEVELS)],
            'supervision.permissoes' => ['array'],
            'supervision.permissoes.*' => [Rule::in(Agent::MANAGER_PERMISSIONS)],
            'supervision.relatorio' => [Rule::in(Agent::REPORT_PERIODS)],
            'supervision.repeticao' => ['integer', 'min:0', 'max:20'],
        ]);
        if (isset($data['supervision'])) {
            abort_unless($model->isSupervisor(), 422);
            $merged = Agent::supervisionSettings([...Agent::supervisionSettings($model->settings), ...$data['supervision']]);
            // O especialista em modelos é uma função à parte: não vira supervisor nem gerente, e vice-versa (D-161).
            $wasExpert = Agent::supervisionSettings($model->settings)['nivel'] === Agent::LEVEL_MODEL_EXPERT;
            if ($wasExpert !== ($merged['nivel'] === Agent::LEVEL_MODEL_EXPERT)) {
                throw ValidationException::withMessages(['supervision.nivel' => 'O especialista em modelos não troca de função. Crie outro agente.']);
            }
            // Supervisor supervisiona agentes de atendimento; gerente, os supervisores; o especialista confere todos.
            $allowed = match ($merged['nivel']) {
                Agent::LEVEL_MANAGER => $this->supervisorIds($model->id),
                Agent::LEVEL_MODEL_EXPERT => [],
                default => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->pluck('id')->all(),
            };
            foreach ($merged['supervisiona'] as $i => $id) {
                if (! in_array($id, $allowed, true)) {
                    throw ValidationException::withMessages(["supervision.supervisiona.$i" => match ($merged['nivel']) {
                        Agent::LEVEL_MANAGER => 'Um gerente cuida de supervisores (agentes de supervisão de nível supervisor).',
                        Agent::LEVEL_MODEL_EXPERT => 'O especialista em modelos confere todos os agentes: não há lista para escolher.',
                        default => 'Um supervisor supervisiona agentes de atendimento.',
                    }]);
                }
            }
            $data['settings'] = [...$model->settings, ...$merged];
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
    /**
     * Uma mensagem na conversa de teste (D-122): a conversa fica gravada para a pessoa voltar a ela.
     * Sem `chat_id`, começa uma conversa nova.
     */
    public function test(Request $request, string $agent, AgentTester $tester, TestAttachments $attachments): JsonResponse
    {
        $model = $this->find($agent);
        $user = $this->user($request);
        abort_unless($user->canOperate(), 403);
        $data = $request->validate([
            'chat_id' => ['nullable', 'string'],
            'request_id' => ['nullable', 'uuid'],
            'text' => ['nullable', 'string', 'max:8000'],
            'file' => ['nullable', 'file', 'max:'.(int) ceil((int) config('ane.media.max_upload_bytes') / 1024)],
        ]);
        $text = trim((string) ($data['text'] ?? ''));
        $file = $request->file('file');
        $file = $file instanceof UploadedFile ? $file : null;
        if ($text === '' && $file === null) {
            throw ValidationException::withMessages(['text' => 'Escreva uma mensagem ou anexe um arquivo.']);
        }
        $chat = isset($data['chat_id'])
            ? AgentTestChat::query()->where('agent_id', $model->id)->where('user_id', $user->id)->findOrFail((string) $data['chat_id'])
            : new AgentTestChat(['agent_id' => $model->id, 'user_id' => $user->id,
                'title' => mb_substr(trim(preg_replace('/\s+/', ' ', $text !== '' ? $text : (string) $file->getClientOriginalName()) ?? ''), 0, 80), 'messages' => []]);

        $message = ['id' => (string) Str::uuid7(), 'role' => 'user', 'text' => $text, 'at' => now()->toIso8601String()];
        if ($file !== null) {
            if (! $chat->exists) {
                $chat->save();
            }
            $message['attachment'] = $attachments->store($file, $chat);
        }
        $messages = [...$chat->messages, $message];
        $chat->messages = $messages;

        try {
            $result = $tester->reply($model, $chat->history());
            $reply = ['id' => (string) Str::uuid7(), 'role' => 'assistant', 'text' => $result->text !== '' ? $result->text : '(resposta vazia)', 'reasoning' => $result->reasoning !== '' ? $result->reasoning : null,
                'latencyMs' => $result->latencyMs, 'costMicros' => $result->costMicros, 'model' => $result->model, 'at' => now()->toIso8601String()];
            $chat->cost_micros += (int) $result->costMicros;
        } catch (LlmException $e) {
            $reply = ['id' => (string) Str::uuid7(), 'role' => 'assistant', 'text' => $e->getMessage(), 'error' => true, 'at' => now()->toIso8601String()];
        }
        // A pessoa clicou em parar enquanto o modelo respondia: guarda só a mensagem dela.
        if (isset($data['request_id']) && TurnCancellation::requested((string) $data['request_id'])) {
            $chat->messages = array_slice($messages, -AgentTestChat::MAX_MESSAGES);
            $chat->save();

            return response()->json(['chat' => self::testChat($chat), 'messages' => $chat->messages, 'reviews' => [], 'supervision' => false, 'stopped' => true]);
        }
        $chat->messages = array_slice([...$messages, $reply], -AgentTestChat::MAX_MESSAGES);
        $chat->save();

        // Modo local com a opção ligada: a resposta passa pela supervisão como um turno real (D-127).
        $supervised = ! ($reply['error'] ?? false) && TestSupervision::enabled($this->tenant()) && SuperviseTurnJob::supervisorsOf([$model->id], sample: false) !== [];
        if ($supervised) {
            SuperviseTestChatJob::dispatch($this->tenant()->id, $chat->id, (string) $reply['id']);
        }

        return response()->json(['chat' => self::testChat($chat), 'messages' => $chat->messages, 'reviews' => [], 'supervision' => $supervised],
            ($reply['error'] ?? false) ? 502 : 200);
    }

    /** Miniatura de uma página de um anexo da conversa de teste (JPEG já sem metadados). */
    public function testAttachment(Request $request, string $agent, string $chat, int $message, int $page, TestAttachments $attachments): HttpResponse
    {
        $model = $this->find($agent);
        $found = AgentTestChat::query()->where('agent_id', $model->id)->where('user_id', $this->user($request)->id)->findOrFail($chat);
        $attachment = $found->messages[$message]['attachment'] ?? null;
        $bytes = is_array($attachment) ? $attachments->page($attachment, $page) : null;
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Conversas de teste da pessoa com este agente (lista) ou uma delas (com as mensagens). */
    public function testChats(Request $request, string $agent, ?string $chat = null): JsonResponse
    {
        $model = $this->find($agent);
        $query = AgentTestChat::query()->where('agent_id', $model->id)->where('user_id', $this->user($request)->id);
        if ($chat !== null) {
            $found = $query->findOrFail($chat);
            $reviews = SupervisionReview::query()->where('test_chat_id', $found->id)->with(['supervisor', 'feedbacks.agent'])->orderBy('created_at')->get()
                ->map(fn (SupervisionReview $r) => [...SupervisionController::present($r), 'messageId' => $r->test_message_id])->values();

            return response()->json(['chat' => self::testChat($found), 'messages' => $found->messages, 'reviews' => $reviews,
                'supervision' => TestSupervision::enabled($this->tenant()) && SuperviseTurnJob::supervisorsOf([$model->id], sample: false) !== []]);
        }

        return response()->json(['chats' => $query->orderByDesc('updated_at')->limit(30)->get()->map(fn (AgentTestChat $c) => self::testChat($c))->values()]);
    }

    /**
     * Conversa de teste PELO FLUXO ATIVO: a mensagem segue o mesmo caminho de um cliente real
     * (ingestão → nó de mídia → agentes publicados → resposta) e vira execução no histórico.
     */
    public function flowTest(Request $request, string $agent, Simulator $simulator, WorkflowRepository $workflows): JsonResponse
    {
        $model = $this->find($agent);
        $user = $this->user($request);
        abort_unless($user->canOperate(), 403);
        $data = $request->validate([
            'chave' => ['nullable', 'string', 'regex:/^'.Simulator::ACCOUNT.':[a-z0-9]{12}$/'],
            'text' => ['nullable', 'string', 'max:'.(int) config('ane.messages.max_text_chars')],
            'file' => ['nullable', 'file', 'max:'.(int) ceil((int) config('ane.media.max_upload_bytes') / 1024)],
        ]);
        $file = $request->file('file');
        $file = $file instanceof UploadedFile ? $file : null;
        if (blank($data['text'] ?? null) && $file === null) {
            throw ValidationException::withMessages(['text' => 'Escreva uma mensagem ou anexe um arquivo.']);
        }
        if ($workflows->activeVersion() === null) {
            throw ValidationException::withMessages(['text' => 'Nenhum fluxo ativo publicado: ative um fluxo para testar por ele.']);
        }
        $key = $data['chave'] ?? Simulator::newConversationKey();
        // O próprio agente roda com o RASCUNHO (o que está sendo testado); os demais, com a versão publicada.
        $simulator->send($key, $data['text'] ?? null, $file, $user, $model->id);

        return response()->json([...$this->flowTestPayload($simulator, $key, $agent), 'flow' => $this->activeFlow($workflows, $agent)]);
    }

    /** Botão parar da conversa direta com o agente (pelo id do pedido em andamento). */
    public function stopTest(Request $request, string $agent): JsonResponse
    {
        $this->find($agent);
        abort_unless($this->user($request)->canOperate(), 403);
        $data = $request->validate(['request_id' => ['required', 'uuid']]);
        TurnCancellation::request($data['request_id']);

        return response()->json(['ok' => true]);
    }

    /** Botão parar da conversa de teste pelo fluxo. */
    public function stopFlowTest(Request $request, string $agent, string $key, Simulator $simulator, WorkflowRepository $workflows): JsonResponse
    {
        $this->find($agent);
        abort_unless($this->user($request)->canOperate(), 403);
        abort_unless((bool) preg_match('/^'.Simulator::ACCOUNT.':[a-z0-9]{12}$/', $key), 404);
        $stopped = $simulator->stop($key);

        return response()->json([...$this->flowTestPayload($simulator, $key, $agent), 'flow' => $this->activeFlow($workflows, $agent), 'stopped' => $stopped]);
    }

    /** Sem chave: só diz se há fluxo ativo com este agente (a aba de teste passa por ele quando há). */
    public function flowTestState(Request $request, string $agent, Simulator $simulator, WorkflowRepository $workflows, ?string $key = null): JsonResponse
    {
        $this->find($agent);
        abort_unless($this->user($request)->canOperate(), 403);
        if ($key === null) {
            return response()->json(['flow' => $this->activeFlow($workflows, $agent)]);
        }
        abort_unless((bool) preg_match('/^'.Simulator::ACCOUNT.':[a-z0-9]{12}$/', $key), 404);

        return response()->json([...$this->flowTestPayload($simulator, $key, $agent), 'flow' => $this->activeFlow($workflows, $agent)]);
    }

    /**
     * Estado da conversa de teste pelo fluxo + revisões da supervisão de cada resposta
     * (`messageId` = primeira mensagem enviada no turno revisado) e se ainda há revisão a caminho.
     *
     * @return array<string, mixed>
     */
    private function flowTestPayload(Simulator $simulator, string $key, string $agent): array
    {
        $state = $simulator->state($key);
        $conversationId = $state['conversationId'];
        if (! is_string($conversationId)) {
            return [...$state, 'reviews' => [], 'reviewPending' => false];
        }
        $executions = Execution::query()->where('conversation_id', $conversationId)->where('dry_run', false)->get(['id', 'turn_id', 'status', 'finished_at']);
        $firstOut = Message::query()->whereIn('turn_id', $executions->pluck('turn_id')->filter())->where('direction', Message::DIRECTION_OUT)
            ->orderBy('part')->get(['id', 'turn_id'])->unique('turn_id')->pluck('id', 'turn_id');
        $turnOf = $executions->pluck('turn_id', 'id');
        $reviews = SupervisionReview::query()->whereIn('execution_id', $executions->pluck('id'))->with(['supervisor', 'feedbacks.agent'])->orderBy('created_at')->get();
        $last = $executions->sortByDesc('finished_at')->first();
        $pending = $last !== null && $last->status === Execution::OK && $last->finished_at !== null && $last->finished_at->gt(now()->subMinutes(3))
            && ! $reviews->contains('execution_id', $last->id) && SuperviseTurnJob::supervisorsOf([$agent], sample: false) !== [];

        return [
            ...$state,
            'reviews' => $reviews->map(fn (SupervisionReview $r) => [...SupervisionController::present($r), 'messageId' => $firstOut[$turnOf[$r->execution_id] ?? ''] ?? null])->values(),
            'reviewPending' => $pending,
        ];
    }

    /** @return array<string, mixed>|null */
    private function activeFlow(WorkflowRepository $workflows, string $agent): ?array
    {
        $version = $workflows->activeVersion();
        if ($version === null) {
            return null;
        }

        return [
            'id' => $version->workflow_id,
            'name' => $version->workflow->name,
            'version' => $version->version,
            'includesAgent' => in_array($agent, $version->toGraph()->agentIds(), true),
        ];
    }

    public function deleteTestChat(Request $request, string $agent, string $chat, TestAttachments $attachments): JsonResponse
    {
        $model = $this->find($agent);
        $found = AgentTestChat::query()->where('agent_id', $model->id)->where('user_id', $this->user($request)->id)->findOrFail($chat);
        $attachments->purge($found);
        $found->delete();

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private static function testChat(AgentTestChat $chat): array
    {
        return ['id' => $chat->id, 'title' => $chat->title, 'count' => count($chat->messages), 'costMicros' => $chat->cost_micros, 'updatedAt' => $chat->updated_at->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function detail(Agent $agent): array
    {
        $versions = AgentVersion::query()->where('agent_id', $agent->id)->with('model')->orderByDesc('version')->get();
        $feedbacks = AgentFeedback::query()
            ->where(fn ($q) => $agent->isSupervisor() ? $q->where('from_agent_id', $agent->id)->orWhere('agent_id', $agent->id) : $q->where('agent_id', $agent->id))
            ->with(['fromAgent', 'agent', 'review'])->orderByDesc('created_at')->limit(40)->get();

        $edits = PromptEdit::query()->where($agent->isSupervisor() ? 'supervisor_id' : 'agent_id', $agent->id)
            ->with(['agent', 'supervisor', 'review'])->orderByDesc('created_at')->limit(30)->get();

        return [
            'id' => $agent->id,
            'key' => $agent->key,
            'kind' => $agent->kind,
            'promptEdits' => $edits->map(fn (PromptEdit $e) => [
                'id' => $e->id,
                'status' => $e->status,
                'reason' => $e->reason,
                'before' => $e->before_text,
                'after' => $e->after_text,
                'from' => $e->supervisor->name,
                'to' => $e->agent->name,
                'version' => $e->to_version_id !== null ? AgentVersion::query()->whereKey($e->to_version_id)->value('version') : null,
                'executionId' => $e->review?->execution_id,
                'revertedBy' => $e->reverted_by !== null ? str_replace('painel:', '', $e->reverted_by) : null,
                'editedBy' => $e->edited_by !== null ? str_replace('painel:', '', $e->edited_by) : null,
                'createdAt' => $e->created_at->toIso8601String(),
            ])->values(),
            'supervision' => $agent->isSupervisor() ? Agent::supervisionSettings($agent->settings) : null,
            'feedbacks' => $feedbacks->map(fn (AgentFeedback $f) => [
                'id' => $f->id,
                'kind' => $f->kind,
                'text' => $f->text,
                'active' => $f->active,
                'editedBy' => $f->edited_by !== null ? str_replace('painel:', '', $f->edited_by) : null,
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

    /** Pede ao gerente um relatório agora (fora do horário periódico), ou ao especialista em modelos uma verificação (D-161). */
    public function report(Request $request, string $agent): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $level = $model->isSupervisor() && $model->publishedVersion !== null ? Agent::supervisionSettings($model->publishedVersion->settings)['nivel'] : null;
        if ($level !== Agent::LEVEL_MANAGER && $level !== Agent::LEVEL_MODEL_EXPERT) {
            return back()->with('error', 'Só um gerente ou um especialista em modelos publicado escreve relatórios.');
        }
        $data = $request->validate(['pedido' => ['nullable', 'string', 'max:4000']]);
        if ($level === Agent::LEVEL_MODEL_EXPERT) {
            ModelExpertRunJob::dispatch($model->tenant_id, $model->id, ManagementReport::MANUAL, $data['pedido'] ?? null);

            return back()->with('status', "{$model->name} está conferindo o modelo de todos os agentes. O resultado aparece em Gestão, na aba Relatórios, em alguns instantes.");
        }
        ManagerRunJob::dispatch($model->tenant_id, $model->id, ManagementReport::MANUAL, null, $data['pedido'] ?? null);

        return back()->with('status', "{$model->name} está analisando a operação dos últimos 7 dias. O relatório aparece em Gestão em alguns instantes.");
    }

    /**
     * Supervisores (nível supervisor) ativos.
     *
     * @return list<string>
     */
    private function supervisorIds(?string $except = null): array
    {
        return array_values(Agent::query()->active()->where('kind', Agent::KIND_SUPERVISION)->when($except, fn ($q) => $q->whereKeyNot($except))->get()
            ->filter(fn (Agent $a) => Agent::supervisionSettings($a->settings)['nivel'] === Agent::LEVEL_SUPERVISOR)->pluck('id')->all());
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

    /** Edita o trecho que o supervisor escreveu no prompt (D-141): publica nova versão com o texto da pessoa. */
    public function updatePromptEdit(Request $request, string $agent, string $edit): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $item = PromptEdit::query()->where('agent_id', $model->id)->findOrFail($edit);
        $data = $request->validate(['after' => ['required', 'string', 'max:4000']]);
        $before = $item->after_text;
        $version = app(PromptEditor::class)->amend($item, $data['after'], AuditLogger::actor($this->user($request)));
        $this->audit->log('edit_prompt_edit', $model, ['trecho' => $before], ['trecho' => $item->fresh()?->after_text, 'version' => $version->version]);

        return back()->with('status', "Ajuste editado: {$model->name} publicado na versão {$version->version}.");
    }

    /** Desfaz um ajuste do supervisor no prompt do atendente (D-138): volta a versão anterior. */
    public function revertPromptEdit(Request $request, string $agent, string $edit): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = $this->find($agent);
        $item = PromptEdit::query()->where(fn ($q) => $q->where('agent_id', $model->id)->orWhere('supervisor_id', $model->id))->findOrFail($edit);
        $version = app(PromptEditor::class)->revert($item, AuditLogger::actor($this->user($request)));
        $this->audit->log('revert_prompt_edit', $model, after: ['edit' => $item->id, 'version' => $version->version]);

        return back()->with('status', "Ajuste desfeito: {$item->agent->name} voltou ao prompt anterior (versão {$version->version}).");
    }

    /**
     * Contexto do gerador de prompt de um supervisor: os agentes que ele supervisiona.
     *
     * @return array<string, mixed>
     */
    private function supervisionContext(Agent $agent): array
    {
        $settings = Agent::supervisionSettings($agent->settings);
        $ids = $settings['supervisiona'];
        if ($settings['nivel'] === Agent::LEVEL_MODEL_EXPERT) {
            return [
                'cargo' => 'especialista em modelos de IA: confere periodicamente se o modelo de cada agente é bom e compatível com o trabalho dele e propõe trocas (sempre aprovadas por uma pessoa)',
                'agentes_conferidos' => 'todos os agentes ativos (atendimento, supervisores e gerentes)',
                'pode_propor_troca_de_modelo' => $settings['sugerir_modelo'],
            ];
        }
        if ($settings['nivel'] === Agent::LEVEL_MANAGER) {
            return [
                'cargo' => 'gerente da operação: cuida dos supervisores, escreve relatórios e propõe mudanças no sistema (sempre aprovadas por uma pessoa)',
                'supervisores_sob_gestao' => Agent::query()->active()->whereIn('id', $ids)->orderBy('name')->get()
                    ->map(fn (Agent $a) => ['nome' => $a->name, 'papel' => $a->role])->values()->all(),
                'pode_propor' => $settings['permissoes'],
            ];
        }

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
