<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Management\ManagementTriggers;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Supervisor;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnCancellation;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnFailed;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnResult;
use App\Domain\FollowUp\FollowUp;
use App\Domain\FollowUp\FollowUpSettings;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Media\MediaProblem;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Media\Pdf\PasswordedFiles;
use App\Domain\Memory\HistoryLoader;
use App\Domain\Memory\MemoryWindow;
use App\Domain\Memory\StateChange;
use App\Domain\Memory\StateRepository;
use App\Domain\Memory\StateWorkspace;
use App\Domain\Panel\Simulator;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turno com a plataforma de agentes (substitui o motor YAML): executa o grafo do fluxo ativo e devolve
 * a resposta e o novo contexto no TurnResult; o orquestrador confirma tudo numa transação.
 *
 * Falha de modelo (agente sem resposta válida) → TurnFailed: o turno é reagendado. Falha de
 * configuração ou proteção estourada sem saída `erro` → turno sem resposta, execução marcada como
 * falha (aparece em Execuções); reprocessar não mudaria o resultado.
 */
final class AgentTurnHandler implements TurnHandler
{
    private const RETRYABLE = [ExecutionError::AGENT_FAILED, ExecutionError::INVALID_OUTPUT];

    public function __construct(
        private readonly WorkflowRepository $workflows,
        private readonly StateRepository $states,
        private readonly HistoryLoader $history,
        private readonly GraphRunner $runner,
        private readonly MessagePacker $packer,
        private readonly Supervisor $supervisor,
        private readonly ManagementTriggers $triggers,
    ) {}

    public function handle(TurnContext $context): TurnResult
    {
        $version = $context->turn->workflow_version_id !== null && $context->turn->dry_run
            ? WorkflowVersion::query()->with('workflow')->find($context->turn->workflow_version_id)
            : $this->workflows->versionFor($context->conversation);
        if ($version === null) {
            throw new TurnFailed('Nenhum fluxo ativo publicado.', 'sem_fluxo_publicado');
        }
        $graph = $version->toGraph();
        $params = $this->workflows->parameters($version);
        $state = $this->states->load($context->conversation);
        $ws = new StateWorkspace($state);

        $analyses = MediaAnalysis::query()
            ->where('conversation_id', $context->conversation->id)
            // Dry-run: as análises que o turno original consumiu; turno normal: as ainda não aplicadas.
            ->when($context->turn->dry_run,
                fn ($q) => $q->where('applied_turn_id', $context->turn->dry_run_of),
                fn ($q) => $q->whereNull('applied_at'))
            ->whereIn('status', [MediaAnalysis::ANALYZED, MediaAnalysis::REJECTED])
            ->orderBy('created_at')->orderBy('page')
            ->get();
        $details = array_values($analyses->map(fn (MediaAnalysis $a) => self::mediaEvent($a))->all());

        $memorySince = MemoryWindow::since($context->tenant, $context->turn->dry_run ? $context->turn->first_message_at : null);

        $recorder = new ExecutionRecorder;
        $execution = $recorder->start([
            'workflow_version_id' => $version->id,
            'conversation_id' => $context->conversation->id,
            'turn_id' => $context->turn->id,
            'dry_run' => (bool) $context->turn->dry_run,
        ]);

        $run = new RunState(
            turn: $context,
            graph: $graph,
            params: $params,
            ws: $ws,
            recorder: $recorder,
            tools: new ToolContext($params, $context->conversation->id, $context->turn->id),
            agents: $this->loadAgents($graph, self::draftAgentId($context)),
            media: self::mediaSummary($details),
            mediaDetails: $details,
            history: $this->history->forTurn($context->turn, (int) $params->get('historico.interacoes'), $memorySince),
            clientText: trim($context->messages->map(fn (Message $m) => (string) $m->content)->implode("\n")),
        );

        $run->memorySince = $memorySince;
        $run->forgotMessages = $memorySince !== null && $this->history->hasOlder($context->turn, $memorySince);
        $run->fileNotes = PasswordedFiles::notes($context->turn);
        $run->followUp = $this->followUpAgent($context->conversation->id);

        try {
            $this->runner->run($run);
        } catch (ExecutionError $e) {
            $recorder->finish($e->reason === ExecutionError::CANCELLED ? Execution::DISCARDED : Execution::FAILED, $this->summary($run, error: $e->getMessage()));
            if (in_array($e->reason, self::RETRYABLE, true)) {
                throw new TurnFailed($e->getMessage(), $e->reason);
            }

            return new TurnResult(audit: ['decision' => ['execution_id' => $execution->id, 'erro' => $e->reason]], workflowVersionId: $version->id);
        }

        // Parada pedida enquanto o último modelo respondia: não entrega nada.
        if (TurnCancellation::requested($context->turn->id)) {
            $recorder->finish(Execution::DISCARDED, $this->summary($run, error: 'Parada pedida no painel.'));

            return new TurnResult(audit: ['decision' => ['execution_id' => $execution->id, 'erro' => ExecutionError::CANCELLED]], workflowVersionId: $version->id);
        }
        $this->superviseBeforeSend($context, $execution, $run, array_values($analyses->all()));
        $messages = $this->packer->pack($run->drafts, $params);
        $recorder->finish($messages !== [] ? Execution::OK : Execution::NO_REPLY, $this->summary($run, $messages !== [] ? array_map(fn ($m) => $m->text, $messages) : []));

        return new TurnResult(
            messages: $messages,
            etapa: $run->etapa(),
            status: match (true) {
                $run->finished => ConversationStatus::Encerrada,
                $messages !== [] => ConversationStatus::AguardandoCliente,
                default => null,
            },
            flowVersion: $version->label(),
            stateChange: new StateChange($ws->state(), $ws->mutations(), $state->version, null),
            audit: [
                'decision' => [
                    'execution_id' => $execution->id,
                    'agente' => $run->responsible(),
                    'acao' => $run->lastAction,
                    'passagens' => $run->transferPairs,
                ],
                'parameters' => $params->values,
            ],
            mediaAnalysisIds: array_values(array_map(fn (MediaAnalysis $a) => $a->id, $analyses->all())),
            workflowVersionId: $version->id,
            exportToBitrix: $run->exportToBitrix,
        );
    }

    /**
     * D-139: os supervisores revisam a resposta antes de ela ir ao cliente. Se um deles corrigir, a
     * resposta corrigida vai no lugar da do agente (uma resposta só, sem "corrigindo" depois). Sem
     * tempo, com falha do modelo ou com a mensagem padrão de impedimento, a do agente segue como está.
     *
     * @param  list<MediaAnalysis>  $media
     */
    private function superviseBeforeSend(TurnContext $context, Execution $execution, RunState $run, array $media): void
    {
        // Mensagens fixas do fluxo (ex.: mensagem final do roteiro) não passam pela revisão: o texto é oficial.
        $onlyFlow = $run->draftOwners !== [] && array_diff($run->draftOwners, ['fluxo']) === [];
        if (! config('ane.supervision.before_send') || $context->turn->dry_run || $run->drafts === [] || $run->impediment || $onlyFlow) {
            return;
        }
        $started = $context->turn->started_at ?? now();
        $budget = min((int) config('ane.supervision.before_send_budget_s'), (int) config('ane.supervision.turn_limit_s') - (int) $started->diffInSeconds(now()));
        if ($budget < 15) {
            $run->recorder->event('supervisao.sem_tempo', ['segundos_restantes' => $budget]);

            return;
        }
        $deadline = microtime(true) + $budget;
        foreach (SuperviseTurnJob::supervisorsFor($execution) as $agent) {
            $left = (int) floor($deadline - microtime(true));
            if ($left < 10) {
                $run->recorder->event('supervisao.sem_tempo', ['supervisor' => $agent->key, 'segundos_restantes' => $left]);
                break;
            }
            // Só o que o agente escreveu é revisado; o que o fluxo acrescentou (textos fixos, imagens) segue depois.
            $agentDrafts = $flowDrafts = [];
            foreach ($run->drafts as $i => $draft) {
                ($run->draftOwners[$i] ?? null) === 'fluxo' ? $flowDrafts[] = $draft : $agentDrafts[] = $draft;
            }
            if ($agentDrafts === []) {
                break;
            }
            try {
                $result = $this->supervisor->reviewBeforeSend($agent, $execution, $context->turn, $agentDrafts, $run->ws->state(), $media, $left);
            } catch (Throwable $e) {
                Log::warning('supervisao.antes_do_envio_falhou', ['supervisor' => $agent->key, 'erro' => $e->getMessage()]);

                continue;
            }
            if ($result === null) {
                continue;
            }
            if ($result['mensagens'] !== null) {
                $run->recorder->event('supervisao.substituiu', ['supervisor' => $agent->key, 'review_id' => $result['review']->id,
                    'original' => $run->drafts, 'nova' => $result['mensagens']]);
                $run->drafts = [...$result['mensagens'], ...$flowDrafts];
                $run->draftOwners = [...array_fill(0, count($result['mensagens']), 'supervisao'), ...array_fill(0, count($flowDrafts), 'fluxo')];
            }
            try {
                $this->triggers->afterReview($result['review']);
            } catch (Throwable $e) {
                Log::warning('gestao.gatilho_falhou', ['erro' => $e->getMessage()]);
            }
        }
    }

    /**
     * Agente cujo rascunho roda no fluxo: só em conversas do simulador (teste no painel), pedido
     * pela conversa de teste do agente. Conversas de clientes sempre usam a versão publicada.
     */
    private static function draftAgentId(TurnContext $context): ?string
    {
        if (! str_starts_with($context->conversation->conversation_key, Simulator::ACCOUNT.':')) {
            return null;
        }
        foreach ($context->messages->reverse() as $message) {
            $id = $message->caller_context[Simulator::DRAFT_CONTEXT] ?? null;
            if (is_string($id)) {
                return $id;
            }
        }

        return null;
    }

    /** Depois do primeiro contato enviado, quem atende o lead é o agente de follow-up, esteja ou não no fluxo. */
    private function followUpAgent(string $conversationId): ?LoadedAgent
    {
        $followUp = FollowUp::query()->where('conversation_id', $conversationId)->where('sent', '>', 0)->first();
        $webhook = $followUp !== null ? TeamWebhook::query()->find($followUp->team_webhook_id) : null;
        if ($followUp === null || $webhook === null || ! FollowUpSettings::from($webhook->follow_up)->enabled) {
            return null;
        }
        $agent = Agent::query()->active()->find($followUp->agent_id);
        $version = $agent?->published_version_id !== null ? AgentVersion::query()->find($agent->published_version_id) : null;
        $model = $version !== null ? ProviderModel::query()->with('connection')->where('enabled', true)->find($version->provider_model_id) : null;

        return $agent === null || $version === null || $model === null ? null
            : new LoadedAgent($agent, $version, $model, $version->fallback_model_id !== null ? ProviderModel::query()->with('connection')->where('enabled', true)->find($version->fallback_model_id) : null, '');
    }

    /**
     * Agentes do grafo, com a versão publicada e os modelos habilitados.
     *
     * @return array<string, LoadedAgent>
     */
    private function loadAgents(Graph $graph, ?string $draftAgentId = null): array
    {
        $loaded = [];
        $agents = Agent::query()->whereIn('id', $graph->agentIds())->whereNull('archived_at')->get()->keyBy('id');
        $versions = AgentVersion::query()->whereIn('id', $agents->pluck('published_version_id')->filter())->get()->keyBy('id');
        $draft = $draftAgentId !== null ? $agents->get($draftAgentId)?->draftVersion() : null;
        $modelIds = $versions->pluck('provider_model_id')->merge($versions->pluck('fallback_model_id'))
            ->push($draft?->provider_model_id, $draft?->fallback_model_id)->filter();
        $models = ProviderModel::query()->with('connection')->where('enabled', true)->whereIn('id', $modelIds)->get()->keyBy('id');

        $guidance = [];
        $feedbacks = AgentFeedback::query()->whereIn('agent_id', $agents->keys())->where('active', true)
            ->whereIn('kind', AgentFeedback::GUIDING)->with('fromAgent')->orderByDesc('created_at')->get();
        foreach ($feedbacks as $feedback) {
            if (count($guidance[$feedback->agent_id] ?? []) < AgentFeedback::IN_CONTEXT) {
                $guidance[$feedback->agent_id][] = ['de' => $feedback->fromAgent->name, 'tipo' => $feedback->kind, 'texto' => $feedback->text];
            }
        }

        foreach ($graph->nodesOfType('agente') as $node) {
            $agent = $agents->get((string) ($node['data']['agent_id'] ?? ''));
            $version = $agent !== null && $draft !== null && $agent->id === $draftAgentId
                ? $draft
                : ($agent !== null ? $versions->get((string) $agent->published_version_id) : null);
            $model = $version !== null ? $models->get($version->provider_model_id) : null;
            if ($agent === null || $version === null || $model === null) {
                continue; // o nó falha com erro de configuração quando for alcançado
            }
            $loaded[$agent->id] = new LoadedAgent($agent, $version, $model, $version->fallback_model_id !== null ? $models->get($version->fallback_model_id) : null, $node['id'],
                array_reverse($guidance[$agent->id] ?? []));
        }

        return $loaded;
    }

    /**
     * @param  list<string>  $messages
     * @return array<string, mixed>
     */
    private function summary(RunState $run, array $messages = [], ?string $error = null): array
    {
        return [
            'etapa' => $run->etapa(),
            'final_agent_key' => $run->responsible(),
            'transfers' => $run->transfers,
            'output' => ['mensagens' => $messages, 'acao' => $run->lastAction, 'concluiu' => $run->finished],
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
        ];
    }

    /** @return array<string, mixed> evento completo (com valores; fica só no backend) */
    private static function mediaEvent(MediaAnalysis $analysis): array
    {
        return [
            'analysis_id' => $analysis->id,
            'status' => $analysis->status,
            'tipo' => $analysis->classification,
            'subtipo' => $analysis->document_subtype,
            'lado' => $analysis->side,
            'pagina' => $analysis->page,
            'campos' => $analysis->fields ?? [],
            'validacoes' => $analysis->validations,
            'problemas' => $analysis->problems,
            'sinais' => $analysis->signals,
        ];
    }

    /**
     * Para os agentes: tipo, lado, problemas e QUAIS campos foram lidos — nunca os valores (exceto a
     * leitura incerta que o cliente precisa confirmar).
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private static function mediaSummary(array $events): array
    {
        // Páginas de continuação do mesmo documento (ex.: página 2 de um PDF) não são arquivos
        // separados: os campos e validações ficam na página principal, e listá-las vazias confunde.
        $events = array_values(array_filter($events, fn (array $e) => ($e['sinais']['parte_de'] ?? null) === null));

        return array_map(fn (array $e) => [
            // falha_tecnica: o sistema não conseguiu ler (modelo fora, erro de chamada); o arquivo pode estar ótimo.
            'situacao' => match (true) {
                (bool) ($e['sinais']['falha_analise'] ?? false) => 'falha_tecnica',
                // Fatura boa; só falta perguntar ao cliente o que está em `perguntar_ao_cliente` (D-159).
                (array) $e['problemas'] === [MediaProblem::LEITURA_PARCIAL] => 'leitura_parcial',
                $e['status'] === MediaAnalysis::REJECTED || (array) $e['problemas'] !== [] => 'com_problemas',
                default => 'lido',
            },
            'tipo' => $e['tipo'],
            'subtipo' => $e['subtipo'],
            'lado' => $e['lado'],
            'problemas' => $e['problemas'],
            'validacoes' => $e['validacoes'],
            'campos_lidos' => array_keys(array_filter((array) $e['campos'], fn ($f) => is_array($f) && ($f['valor'] ?? null) !== null)),
            ...(($ask = (array) ($e['validacoes']['fatura']['a_confirmar'] ?? [])) !== []
                ? ['perguntar_ao_cliente' => array_map(fn ($f) => ['campo' => $f,
                    // Nome lido com dúvida pode ser palpite: mostrá-lo induz o cliente a confirmar um nome errado.
                    ...($f !== 'titular_nome' && ($e['campos'][$f]['valor'] ?? null) !== null ? ['leitura_incerta' => $e['campos'][$f]['valor']] : [])], $ask)] : []),
            'analise_falhou' => (bool) ($e['sinais']['falha_analise'] ?? false),
        ], $events);
    }
}
