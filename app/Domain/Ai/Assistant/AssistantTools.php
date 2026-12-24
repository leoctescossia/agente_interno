<?php

namespace App\Domain\Ai\Assistant;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\AgentTools;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Assistant\Models\AssistantMessage;
use App\Domain\Ai\Assistant\Models\AssistantThread;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Management\ManagerFlowTools;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\GraphValidator;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Panel\AuditLogger;
use App\Models\User;

/**
 * Ferramentas do assistente do painel (D-125). Ele lê agentes, fluxos, base e conversas (estas mascaradas, D-167) e muda só RASCUNHOS,
 * com as permissões de quem pediu (admin). Publicar e ativar viram uma ação que a pessoa confirma
 * no chat (`pedir_confirmacao`): nada chega aos clientes sem esse clique.
 */
final class AssistantTools
{
    public const ACTIONS = ['publicar_agente', 'publicar_fluxo', 'ativar_fluxo'];

    public function __construct(
        private readonly AgentService $agents,
        private readonly WorkflowService $workflows,
        private readonly WorkflowRepository $repository,
        private readonly GraphValidator $validator,
        private readonly ToolRunner $runner,
        private readonly AuditLogger $audit,
        private readonly ConversationReader $conversations,
    ) {}

    /** @return list<ChatTool> */
    public static function definitions(): array
    {
        $object = fn (array $properties, ?array $required = null) => ['type' => 'object', 'additionalProperties' => false,
            'required' => $required ?? array_keys($properties), 'properties' => $properties];
        $string = fn (string $description = '') => ['type' => 'string', ...($description !== '' ? ['description' => $description] : [])];
        $nullable = fn (string $description = '') => ['type' => ['string', 'null'], ...($description !== '' ? ['description' => $description] : [])];

        return [
            new ChatTool('listar_agentes', 'Lista os agentes (atendimento, supervisores, gerentes) com papel, modelo e se o rascunho tem mudanças não publicadas.', $object([])),
            new ChatTool('ver_agente', 'Tudo de um agente: papel, instruções, prompt do rascunho, modelo, ferramentas, configuração e versão publicada.', $object(['agente' => $string('chave do agente')])),
            new ChatTool('listar_modelos', 'Modelos habilitados (id, nome, conexão, preço e capacidades), para escolher o modelo de um agente.', $object([])),
            new ChatTool('criar_agente', 'Cria um agente novo (rascunho, sem publicar).', $object([
                'nome' => $string(), 'tipo' => ['type' => 'string', 'enum' => ['atendimento', 'supervisor', 'gerente']],
                'papel' => $string('uma frase sobre a função'), 'instrucoes' => $string('o que ele deve fazer e como'),
                'modelo_id' => $nullable('id de listar_modelos'),
            ])),
            new ChatTool('editar_agente', 'Muda o RASCUNHO de um agente. Campos null ficam como estão. Prompt informado passa a valer como escrito (modo manual).', $object([
                'agente' => $string('chave do agente'),
                'nome' => $nullable(), 'papel' => $nullable(), 'instrucoes' => $nullable(), 'prompt' => $nullable('prompt completo'),
                'modelo_id' => $nullable(), 'contingencia_id' => $nullable('modelo de contingência; "" remove'),
                'esforco' => ['type' => ['string', 'null'], 'enum' => [...ChatRequest::EFFORTS, null]],
                'ferramentas' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
            ])),
            new ChatTool('ver_fluxo', 'Lista os fluxos e devolve o JSON completo do rascunho de um deles (o ativo, se fluxo_id for null), com os problemas que impedem publicar.', $object([
                'fluxo_id' => $nullable(),
            ])),
            new ChatTool('salvar_fluxo', 'Cria um fluxo (fluxo_id null) ou substitui o RASCUNHO de um fluxo. Não publica. Devolve os problemas que impedem publicar.', $object([
                'fluxo_id' => $nullable(), 'nome' => $string(),
                'grafo' => $string('JSON do fluxo completo: {nodes, edges, stages, fields, params}, no formato de ver_fluxo'),
            ])),
            new ChatTool('buscar_base', 'Busca trechos aprovados da base de conhecimento.', $object(['consulta' => $string()])),
            new ChatTool('buscar_conversas', 'Lista conversas de clientes (mais recentes primeiro) com nome, etapa e recusas de fatura. Só leitura.', $object([
                'busca' => $nullable('nome ou telefone; null lista todas'),
                'dias' => ['type' => ['integer', 'null'], 'description' => 'período; null = 30'],
                'somente_recusados' => ['type' => ['boolean', 'null'], 'description' => 'só quem teve fatura recusada'],
            ])),
            new ChatTool('ver_conversa', 'Mensagens, dados guardados, arquivos e o que foi extraído de cada página de uma conversa. Documentos e telefones vêm mascarados. Só leitura.', $object([
                'conversa_id' => $string('id de buscar_conversas'),
            ])),
            new ChatTool('pedir_confirmacao', 'Mostra à pessoa um botão para confirmar uma publicação ou ativação. Use quando o rascunho estiver pronto e a pessoa quiser que valha para os clientes.', $object([
                'acao' => ['type' => 'string', 'enum' => self::ACTIONS],
                'alvo' => $string('chave do agente ou id do fluxo'),
                'resumo' => $string('o que muda para os clientes, em uma ou duas frases'),
            ])),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function run(string $name, array $input, AssistantThread $thread, User $user): array
    {
        return match ($name) {
            'listar_agentes' => $this->listAgents(),
            'ver_agente' => $this->viewAgent((string) ($input['agente'] ?? '')),
            'listar_modelos' => $this->listModels(),
            'criar_agente' => $this->createAgent($input, $user),
            'editar_agente' => $this->editAgent($input, $user),
            'ver_fluxo' => $this->viewFlow(is_string($input['fluxo_id'] ?? null) ? $input['fluxo_id'] : null),
            'salvar_fluxo' => $this->saveFlow($input, $user),
            'buscar_base' => $this->searchKnowledge((string) ($input['consulta'] ?? '')),
            'pedir_confirmacao' => $this->requestConfirmation($input, $thread),
            'buscar_conversas' => $this->searchConversations($input, $user),
            'ver_conversa' => $this->viewConversation((string) ($input['conversa_id'] ?? ''), $user),
            default => ['erro' => "Ferramenta desconhecida: $name"],
        };
    }

    /** @return array<string, mixed> */
    private function listAgents(): array
    {
        return ['agentes' => Agent::query()->active()->with(['model', 'publishedVersion'])->orderBy('kind')->orderBy('name')->get()->map(fn (Agent $a) => [
            'chave' => $a->key, 'nome' => $a->name, 'tipo' => $a->isSupervisor() ? Agent::supervisionSettings($a->settings)['nivel'] : 'atendimento',
            'papel' => $a->role, 'modelo' => $a->model?->label, 'versao_publicada' => $a->publishedVersion?->version, 'mudancas_nao_publicadas' => $a->hasUnpublishedChanges(),
        ])->values()->all()];
    }

    /** @return array<string, mixed> */
    private function viewAgent(string $key): array
    {
        $agent = Agent::query()->active()->with(['model', 'publishedVersion'])->where('key', $key)->first();
        if ($agent === null) {
            return ['erro' => "Agente `$key` não encontrado. Use listar_agentes."];
        }
        $fallback = $agent->fallback_model_id !== null ? ProviderModel::query()->find($agent->fallback_model_id) : null;

        return ['chave' => $agent->key, 'nome' => $agent->name, 'tipo' => $agent->kind, 'papel' => $agent->role, 'instrucoes' => $agent->instructions,
            'prompt' => $agent->prompt, 'modo_do_prompt' => $agent->prompt_mode, 'modelo' => ['id' => $agent->provider_model_id, 'nome' => $agent->model?->label],
            'contingencia' => $fallback !== null ? ['id' => $fallback->id, 'nome' => $fallback->label] : null, 'esforco' => $agent->effort,
            'ferramentas' => $agent->tools, 'ferramentas_disponiveis' => $agent->isSupervisor() ? AgentTools::SUPERVISION : AgentTools::keys(),
            'configuracao_supervisao' => $agent->isSupervisor() ? Agent::supervisionSettings($agent->settings) : null,
            'versao_publicada' => $agent->publishedVersion?->version, 'mudancas_nao_publicadas' => $agent->hasUnpublishedChanges()];
    }

    /** @return array<string, mixed> */
    private function listModels(): array
    {
        return ['modelos' => ProviderModel::query()->with('connection')->where('enabled', true)->orderBy('label')->get()->map(fn (ProviderModel $m) => [
            'id' => $m->id, 'nome' => $m->label, 'conexao' => $m->connection->name,
            'preco_por_milhao' => $m->hasPrice() ? ['entrada' => round($m->input_per_mtok_micros / 1e6, 2), 'saida' => round($m->output_per_mtok_micros / 1e6, 2)] : null,
            'capacidades' => array_keys(array_filter($m->capabilities)),
        ])->values()->all()];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function createAgent(array $input, User $user): array
    {
        $name = mb_substr(trim((string) ($input['nome'] ?? '')), 0, 80);
        if ($name === '') {
            return ['erro' => 'Informe o nome.'];
        }
        $type = (string) ($input['tipo'] ?? 'atendimento');
        $modelId = is_string($input['modelo_id'] ?? null) && $input['modelo_id'] !== '' ? $input['modelo_id'] : null;
        if ($modelId !== null && ! ProviderModel::query()->where('enabled', true)->whereKey($modelId)->exists()) {
            return ['erro' => 'Modelo inexistente ou desabilitado. Use listar_modelos.'];
        }
        $supervision = $type !== 'atendimento';
        $manager = $type === 'gerente';
        $instructions = trim((string) ($input['instrucoes'] ?? ''));
        if ($instructions === '' && $supervision) {
            $instructions = trim((string) file_get_contents(resource_path('prompts/agentes.instrucoes_'.($manager ? 'gerente' : 'supervisor').'.md')));
        }
        $agent = $this->agents->create([
            'name' => $name, 'kind' => $supervision ? Agent::KIND_SUPERVISION : Agent::KIND_SERVICE, 'role' => mb_substr(trim((string) ($input['papel'] ?? '')), 0, 280),
            'instructions' => mb_substr($instructions, 0, 20000), 'provider_model_id' => $modelId,
            'avatar_shape' => 'gota', 'avatar_color' => ['#4fbfa8', '#6b8afd', '#e0a43a', '#d9607a', '#8f6bd9'][random_int(0, 4)],
            ...($supervision ? [
                'settings' => $manager
                    ? ['nivel' => Agent::LEVEL_MANAGER, 'supervisiona' => [], 'permissoes' => Agent::DEFAULT_MANAGER_PERMISSIONS, 'relatorio' => 'diario', 'repeticao' => 3]
                    : ['nivel' => Agent::LEVEL_SUPERVISOR, 'supervisiona' => [], 'amostragem' => 100, 'corrigir_cliente' => true],
                'tools' => ['base_conhecimento'],
            ] : []),
        ]);
        $this->audit->log('create_agent', $agent, after: ['name' => $agent->name, 'kind' => $agent->kind], reason: 'assistente', user: $user);

        return ['criado' => true, 'chave' => $agent->key, 'observacao' => 'Rascunho criado. Escreva o prompt (editar_agente) e, quando estiver pronto, peça confirmação para publicar.'
            .($supervision ? ' Quem ele supervisiona se configura na página do agente.' : '')];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function editAgent(array $input, User $user): array
    {
        $agent = Agent::query()->active()->where('key', (string) ($input['agente'] ?? ''))->first();
        if ($agent === null) {
            return ['erro' => 'Agente não encontrado. Use listar_agentes.'];
        }
        $str = fn (string $key) => is_string($input[$key] ?? null) ? $input[$key] : null;
        $changes = [];
        if (($v = $str('nome')) !== null && trim($v) !== '') {
            $changes['name'] = mb_substr(trim($v), 0, 80);
        }
        foreach (['papel' => ['role', 280], 'instrucoes' => ['instructions', 20000], 'prompt' => ['prompt', 60000]] as $in => [$column, $max]) {
            if (($v = $str($in)) !== null) {
                if (mb_strlen($v) > $max) {
                    return ['erro' => "`$in` passa de $max caracteres."];
                }
                $changes[$column] = trim($v);
            }
        }
        if (isset($changes['prompt'])) {
            $changes['prompt_mode'] = Agent::MODE_MANUAL;
        }
        $enabled = fn (string $id) => ProviderModel::query()->where('enabled', true)->whereKey($id)->exists();
        if (($v = $str('modelo_id')) !== null && $v !== '') {
            if (! $enabled($v)) {
                return ['erro' => 'Modelo inexistente ou desabilitado. Use listar_modelos.'];
            }
            $changes['provider_model_id'] = $v;
        }
        if (($v = $str('contingencia_id')) !== null) {
            if ($v !== '' && ! $enabled($v)) {
                return ['erro' => 'Modelo de contingência inexistente ou desabilitado.'];
            }
            $changes['fallback_model_id'] = $v !== '' ? $v : null;
        }
        if (($v = $str('esforco')) !== null) {
            $changes['effort'] = $v;
        }
        if (is_array($input['ferramentas'] ?? null)) {
            $allowed = $agent->isSupervisor() ? AgentTools::SUPERVISION : AgentTools::keys();
            $tools = array_values(array_unique(array_map('strval', $input['ferramentas'])));
            if (($bad = array_diff($tools, $allowed)) !== []) {
                return ['erro' => 'Ferramentas inválidas: '.implode(', ', $bad).'. Disponíveis: '.implode(', ', $allowed)];
            }
            $changes['tools'] = $tools;
        }
        if ($changes === []) {
            return ['erro' => 'Nada para mudar: informe ao menos um campo.'];
        }
        $model = $changes['provider_model_id'] ?? $agent->provider_model_id;
        if (array_key_exists('fallback_model_id', $changes) || isset($changes['provider_model_id'])) {
            if (($changes['fallback_model_id'] ?? $agent->fallback_model_id) === $model) {
                return ['erro' => 'A contingência precisa ser diferente do modelo principal.'];
            }
        }
        $before = $agent->only(array_keys($changes));
        $agent->fill($changes)->save();
        $this->audit->log('update_agent', $agent, $before, $agent->only(array_keys($changes)), reason: 'assistente', user: $user);

        return ['salvo' => true, 'chave' => $agent->key, 'campos' => array_keys($changes), 'mudancas_nao_publicadas' => $agent->hasUnpublishedChanges(),
            'observacao' => 'Rascunho salvo; os clientes ainda usam a versão publicada.'];
    }

    /** @return array<string, mixed> */
    private function viewFlow(?string $id): array
    {
        $list = Workflow::query()->with('publishedVersion')->whereNull('archived_at')->orderByDesc('active')->orderBy('name')->get();
        $out = ['fluxos' => $list->map(fn (Workflow $w) => ['id' => $w->id, 'nome' => $w->name, 'ativo' => $w->active, 'publicado' => $w->published_version_id !== null])->values()->all()];
        $flow = $id !== null && $id !== '' ? $list->firstWhere('id', $id) : $list->firstWhere('active', true);
        if ($flow === null) {
            return $id !== null ? [...$out, 'erro' => 'Fluxo não encontrado.'] : $out;
        }
        $agents = Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->orderBy('name')->get()
            ->map(fn (Agent $a) => ['agent_id' => $a->id, 'chave' => $a->key, 'nome' => $a->name])->values()->all();

        return [...$out, 'fluxo' => ['id' => $flow->id, 'nome' => $flow->name, 'ativo' => $flow->active, 'grafo' => $flow->graph,
            'rascunho_difere_do_publicado' => $flow->publishedVersion !== null && $flow->graph != $flow->publishedVersion->graph,
            'problemas' => array_column($this->validator->problems(Graph::fromArray($flow->graph)), 'message')],
            'agentes_de_atendimento' => $agents,
            'guia' => 'Nós: gatilho (um), agente (data.agent_id), condicao, midia, conhecimento, transformar, validador, bitrix (envia a adesão ao Bitrix24), resposta (obrigatório). Conexões: fluxo, transferencia, consulta.'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function saveFlow(array $input, User $user): array
    {
        $graph = json_decode((string) ($input['grafo'] ?? ''), true);
        if (! is_array($graph)) {
            return ['erro' => '`grafo` precisa ser o JSON do fluxo.'];
        }
        $name = mb_substr(trim((string) ($input['nome'] ?? '')), 0, 80);
        $id = is_string($input['fluxo_id'] ?? null) && $input['fluxo_id'] !== '' ? $input['fluxo_id'] : null;
        if ($id === null) {
            $flow = $this->workflows->create($name !== '' ? $name : 'Novo fluxo', 'Criado pelo assistente do painel.');
            $this->audit->log('create_workflow', $flow, after: ['name' => $flow->name], reason: 'assistente', user: $user);
        } else {
            $flow = Workflow::query()->whereNull('archived_at')->find($id);
            if ($flow === null) {
                return ['erro' => 'Fluxo não encontrado.'];
            }
            if ($name !== '') {
                $flow->name = $name;
            }
        }
        $this->workflows->saveDraft($flow, ManagerFlowTools::layout($graph));
        $this->audit->log('save_workflow_draft', $flow, reason: 'assistente', user: $user);
        $problems = array_column($this->validator->problems(Graph::fromArray($flow->graph)), 'message');

        return ['fluxo_id' => $flow->id, 'nome' => $flow->name, 'salvo' => true, 'ativo' => $flow->active, 'problemas' => $problems,
            'observacao' => $problems === [] ? 'Rascunho salvo sem problemas. Para valer para os clientes, peça confirmação (publicar_fluxo ou ativar_fluxo).' : 'Rascunho salvo; corrija os problemas.'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function searchConversations(array $input, User $user): array
    {
        $query = is_string($input['busca'] ?? null) ? mb_substr(trim($input['busca']), 0, 120) : null;
        $days = is_numeric($input['dias'] ?? null) ? (int) $input['dias'] : 30;
        $refused = ($input['somente_recusados'] ?? null) === true;
        $this->audit->log(AuditLogger::ASSISTANT_READ, after: ['busca' => $query !== null ? SensitiveData::text($query) : null, 'dias' => $days, 'somente_recusados' => $refused], user: $user);

        return $this->conversations->search($query, $days, $refused);
    }

    /** @return array<string, mixed> */
    private function viewConversation(string $id, User $user): array
    {
        $view = $this->conversations->view($id);
        if ($view === null) {
            return ['erro' => 'Conversa não encontrada. Use buscar_conversas.'];
        }
        $this->audit->log(AuditLogger::ASSISTANT_READ, after: ['conversa' => $id], user: $user);

        return $view;
    }

    /** @return array<string, mixed> */
    private function searchKnowledge(string $query): array
    {
        $result = $this->runner->run(KnowledgeSearchTool::NAME, ['consulta' => mb_substr($query, 0, 1000), 'categorias' => null],
            new ToolContext($this->repository->parameters($this->repository->activeVersion())));

        return $result->ok ? $result->output : ['erro' => $result->error];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function requestConfirmation(array $input, AssistantThread $thread): array
    {
        $action = (string) ($input['acao'] ?? '');
        $target = (string) ($input['alvo'] ?? '');
        $label = match ($action) {
            'publicar_agente' => ($a = Agent::query()->active()->where('key', $target)->first()) !== null ? "Publicar {$a->name}" : null,
            'publicar_fluxo', 'ativar_fluxo' => ($w = Workflow::query()->whereNull('archived_at')->find($target)) !== null
                ? ($action === 'ativar_fluxo' ? "Publicar e ativar {$w->name}" : "Publicar {$w->name}") : null,
            default => null,
        };
        if ($label === null) {
            return ['erro' => 'Ação ou alvo inválido.'];
        }
        AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'evento', 'text' => $label, 'action' => [
            'tipo' => $action, 'alvo' => $target, 'rotulo' => $label, 'resumo' => mb_substr(trim((string) ($input['resumo'] ?? '')), 0, 1000), 'status' => 'pendente',
        ]]);

        return ['aguardando' => true, 'observacao' => 'A pessoa vê um botão para confirmar. Não repita o pedido; avise que está aguardando a confirmação dela.'];
    }
}
