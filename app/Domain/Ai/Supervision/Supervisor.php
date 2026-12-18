<?php

namespace App\Domain\Ai\Supervision;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentTestChat;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\OutboxWriter;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Llm\LlmException;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\StateRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Um agente de supervisão revisa um turno (D-120): lê a conversa, o que cada agente supervisionado
 * fez e as ferramentas que usou; avalia, deixa retornos (bronca, sugestão, elogio) para os agentes
 * e, quando uma informação errada chegou ao cliente, pode mandar a correção.
 */
final class Supervisor
{
    private const MAX_TOOL_ROUNDS = 3;

    private const FORMAT_RETRIES = 1;

    public function __construct(
        private readonly ChatGateway $gateway,
        private readonly ToolRunner $tools,
        private readonly WorkflowRepository $workflows,
        private readonly OutboxWriter $outbox,
        private readonly StateRepository $states,
    ) {}

    /**
     * Agentes supervisionados que trabalharam nesta execução, por chave.
     *
     * @param  list<string>  $supervisedIds
     * @return array<string, AgentVersion>
     */
    public static function supervisedIn(Execution $execution, array $supervisedIds): array
    {
        $versionIds = ExecutionStep::query()->where('execution_id', $execution->id)->whereIn('agent_id', $supervisedIds)
            ->whereNotNull('agent_version_id')->pluck('agent_version_id')->unique()->all();
        $agents = Agent::query()->whereIn('id', $supervisedIds)->get()->keyBy('id');
        $out = [];
        foreach (AgentVersion::query()->whereIn('id', $versionIds)->get() as $version) {
            $agent = $agents->get($version->agent_id);
            if ($agent !== null) {
                $out[$agent->key] = $version;
            }
        }
        // Passos com o rascunho (conversa de teste pelo fluxo): supervisiona o rascunho.
        $drafts = ExecutionStep::query()->where('execution_id', $execution->id)->whereIn('agent_id', $supervisedIds)
            ->whereNull('agent_version_id')->where('node_type', 'agente')->pluck('agent_id')->unique()->all();
        foreach ($drafts as $agentId) {
            $agent = $agents->get($agentId);
            if ($agent !== null && ! isset($out[$agent->key])) {
                $out[$agent->key] = $agent->draftVersion();
            }
        }

        return $out;
    }

    public function review(Agent $supervisor, Execution $execution): ?SupervisionReview
    {
        $version = $supervisor->publishedVersion;
        if ($version === null || SupervisionReview::query()->where('supervisor_id', $supervisor->id)->where('execution_id', $execution->id)->exists()) {
            return null;
        }
        $settings = Agent::supervisionSettings($version->settings);
        $supervised = self::supervisedIn($execution, $settings['supervisiona']);
        $turn = Turn::query()->find($execution->turn_id);
        if ($supervised === [] || $turn === null) {
            return null;
        }
        $base = [
            'supervisor_id' => $supervisor->id, 'supervisor_version_id' => $version->id, 'conversation_id' => $execution->conversation_id,
            'turn_id' => $turn->id, 'execution_id' => $execution->id,
        ];

        return $this->evaluate($supervisor, $version, $settings, $supervised, $base,
            fn (ProviderModel $model) => $this->toolset($version, $model, WorkflowVersion::query()->find($execution->workflow_version_id), $execution->conversation_id, $turn->id),
            fn () => $this->brief($supervisor, $execution, $turn, $supervised),
            new ChatCallContext('supervisao:'.$supervisor->key, 'supervisao', $execution->conversation_id, $turn->id),
            fn (array $correction) => $this->sendCorrection($turn, $correction),
        );
    }

    /**
     * Revisão de uma resposta da aba Conversa do agente (modo local, D-127): o mesmo processo de
     * um turno real (nota, retornos, correção, gatilho do gerente), sobre o RASCUNHO do agente.
     * A correção, quando permitida, entra na própria conversa de teste.
     */
    public function reviewTestChat(Agent $supervisor, AgentTestChat $chat, string $messageId): ?SupervisionReview
    {
        $version = $supervisor->publishedVersion;
        if ($version === null || SupervisionReview::query()->where('supervisor_id', $supervisor->id)->where('test_chat_id', $chat->id)
            ->where('test_message_id', $messageId)->exists()) {
            return null;
        }
        $settings = Agent::supervisionSettings($version->settings);
        $agent = Agent::query()->find($chat->agent_id);
        if ($agent === null || ! in_array($agent->id, $settings['supervisiona'], true) || self::messageIndex($chat, $messageId) === null) {
            return null;
        }
        // O rascunho do agente, no formato de uma versão (só para o resumo; não é gravado).
        $supervised = [$agent->key => (new AgentVersion)->forceFill(['agent_id' => $agent->id, 'name' => $agent->name, 'role' => $agent->role, 'instructions' => $agent->instructions])];
        $base = [
            'supervisor_id' => $supervisor->id, 'supervisor_version_id' => $version->id,
            'test_chat_id' => $chat->id, 'test_agent_id' => $agent->id, 'test_message_id' => $messageId,
        ];

        return $this->evaluate($supervisor, $version, $settings, $supervised, $base,
            fn (ProviderModel $model) => $this->toolset($version, $model, $this->workflows->activeVersion(), null, null),
            fn () => $this->testBrief($supervisor, $chat, $messageId, $supervised),
            new ChatCallContext('supervisao:'.$supervisor->key, 'supervisao'),
            fn (array $correction) => $this->appendTestCorrection($chat, $messageId, $supervisor, $correction),
        );
    }

    /**
     * Pergunta ao modelo e grava a revisão, os retornos e a correção.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, AgentVersion>  $supervised
     * @param  array<string, mixed>  $base
     * @param  \Closure(ProviderModel): array<string, array{tool: ChatTool, run: \Closure(array<string, mixed>): array<string, mixed>}>  $tools
     * @param  \Closure(): string  $brief
     * @param  \Closure(list<string>): string  $correct
     */
    private function evaluate(Agent $supervisor, AgentVersion $version, array $settings, array $supervised, array $base,
        \Closure $tools, \Closure $brief, ChatCallContext $context, \Closure $correct): SupervisionReview
    {
        $model = ProviderModel::query()->with('connection')->where('enabled', true)->find($version->provider_model_id)
            ?? ($version->fallback_model_id !== null ? ProviderModel::query()->with('connection')->where('enabled', true)->find($version->fallback_model_id) : null);
        if ($model === null) {
            return SupervisionReview::create([...$base, 'status' => SupervisionReview::FAILED, 'error' => 'O modelo do supervisor não está habilitado.']);
        }

        try {
            [$output, $result] = $this->ask($supervisor, $version, $model, $brief(), $tools($model), $context, array_keys($supervised));
        } catch (LlmException $e) {
            return SupervisionReview::create([...$base, 'status' => SupervisionReview::FAILED, 'model_label' => $model->label, 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        }

        return DB::transaction(function () use ($base, $output, $result, $model, $supervisor, $supervised, $settings, $correct): SupervisionReview {
            $correction = $output['avaliacao'] !== 'ok' ? $output['correcao_cliente'] : [];
            $review = SupervisionReview::create([
                ...$base,
                'status' => SupervisionReview::OK,
                'verdict' => $output['avaliacao'],
                'score' => $output['nota'],
                'summary' => $output['resumo'],
                'correction' => $correction !== [] ? $correction : null,
                'correction_status' => SupervisionReview::CORRECTION_NONE,
                'model_label' => $model->label,
                'cost_micros' => $result['cost'],
                'latency_ms' => $result['latency'],
            ]);
            foreach ($output['retornos'] as $feedback) {
                $target = $supervised[$feedback['agente']] ?? null;
                if ($target === null) {
                    continue;
                }
                AgentFeedback::create([
                    'agent_id' => $target->agent_id, 'from_agent_id' => $supervisor->id, 'review_id' => $review->id,
                    'kind' => $feedback['tipo'], 'text' => $feedback['texto'],
                    'active' => in_array($feedback['tipo'], AgentFeedback::GUIDING, true),
                ]);
            }
            if ($correction !== []) {
                $review->correction_status = $settings['corrigir_cliente'] ? $correct($correction) : SupervisionReview::CORRECTION_DISABLED;
                $review->save();
            }

            return $review;
        });
    }

    /**
     * @param  array<string, array{tool: ChatTool, run: \Closure(array<string, mixed>): array<string, mixed>}>  $tools
     * @param  list<string>  $keys
     * @return array{0: array{avaliacao: string, nota: int, resumo: string, retornos: list<array{agente: string, tipo: string, texto: string}>, correcao_cliente: list<string>}, 1: array{cost: int, latency: int}}
     *
     * @throws LlmException
     */
    private function ask(Agent $supervisor, AgentVersion $version, ProviderModel $model, string $brief, array $tools, ChatCallContext $context, array $keys): array
    {
        $request = new ChatRequest(
            system: trim($version->prompt)."\n\n".SupervisionContract::instructions(),
            messages: [ChatMessage::user($brief)],
            tools: array_values(array_map(fn (array $t) => $t['tool'], $tools)),
            outputSchema: SupervisionContract::schema($keys),
            schemaName: 'revisao_supervisor',
            effort: ! $model->caps()->effort ? null : match ($version->effort) {
                'low' => 'low', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', default => 'medium',
            },
            showReasoning: false,
            maxOutputTokens: $version->max_output_tokens,
            cacheKey: 'supervisor:'.$version->id,
        );
        $cost = $latency = 0;
        $rounds = self::MAX_TOOL_ROUNDS;
        $retries = self::FORMAT_RETRIES;

        while (true) {
            $result = $this->gateway->chat($model, $request, $context);
            $cost += (int) $result->costMicros;
            $latency += $result->latencyMs;

            if ($result->toolCalls !== [] && $rounds-- > 0) {
                $messages = [...$request->messages, $result->asMessage()];
                foreach ($result->toolCalls as $call) {
                    $handler = $tools[$call->name]['run'] ?? null;
                    $out = $handler !== null ? $handler($call->arguments) : ['erro' => 'ferramenta indisponível'];
                    $messages[] = ChatMessage::toolResult($call->id, (string) json_encode($out, JSON_UNESCAPED_UNICODE), isset($out['erro']));
                }
                $request = $request->withMessages($messages);

                continue;
            }

            $parsed = SupervisionContract::parse($result->json(), $keys);
            if (is_array($parsed)) {
                return [$parsed, ['cost' => $cost, 'latency' => $latency]];
            }
            if ($retries-- <= 0) {
                throw new LlmException("O supervisor não seguiu o formato: $parsed", retryable: false, invalidOutput: true);
            }
            $request = $request->withMessages([...$request->messages, $result->asMessage(),
                ChatMessage::user("Sua resposta não seguiu o formato: $parsed Responda de novo, só com o objeto JSON.")]);
        }
    }

    /**
     * Ferramentas do supervisor: por ora, a base de conhecimento (para conferir a informação certa).
     * Sem fluxo (conversa de teste sem fluxo ativo), valem os parâmetros padrão.
     *
     * @return array<string, array{tool: ChatTool, run: \Closure(array<string, mixed>): array<string, mixed>}>
     */
    private function toolset(AgentVersion $version, ProviderModel $model, ?WorkflowVersion $workflow, ?string $conversationId, ?string $turnId): array
    {
        if (! $model->caps()->tools || ! in_array('base_conhecimento', $version->tools, true)) {
            return [];
        }
        $params = $this->workflows->parameters($workflow);
        $context = new ToolContext($params, $conversationId, $turnId);

        return ['base_conhecimento' => [
            'tool' => new ChatTool('base_conhecimento', 'Busca trechos aprovados da base de conhecimento da empresa, para conferir se o agente informou certo.', [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['consulta'],
                'properties' => ['consulta' => ['type' => 'string', 'description' => 'O que conferir, em poucas palavras.']],
            ]),
            'run' => function (array $input) use ($params, $context): array {
                $categories = $params->get('conhecimento.categorias');
                $result = $this->tools->run(KnowledgeSearchTool::NAME, [
                    'consulta' => mb_substr((string) ($input['consulta'] ?? ''), 0, 1000),
                    'categorias' => is_array($categories) ? array_values($categories) : null,
                ], $context);

                return $result->ok ? $result->output : ['erro' => $result->error];
            },
        ]];
    }

    /** @param array<string, AgentVersion> $supervised */
    private function brief(Agent $supervisor, Execution $execution, Turn $turn, array $supervised): string
    {
        $out = self::agentsSection($supervised);

        $conversation = Conversation::query()->find($execution->conversation_id);
        $state = null;
        if ($conversation !== null) {
            $state = $this->states->load($conversation);
            $out[] = '';
            $out[] = '# Situação';
            $out[] = '- Etapa do cliente depois do turno: '.($execution->etapa ?? $state->etapa() ?? 'não classificada');
        }

        if ($state !== null) {
            $out[] = '';
            $out[] = '# Dados do cliente (estado depois do turno; a fonte entre colchetes indica de onde veio)';
            if ($state->dados === []) {
                $out[] = '(nenhum dado do cliente no estado)';
            }
            foreach ($state->dados as $campo => $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $field = FieldValue::fromArray($raw);
                $value = is_scalar($field->valor) || $field->valor === null
                    ? ($field->valor === null ? '—' : (is_bool($field->valor) ? ($field->valor ? 'sim' : 'não') : (string) $field->valor))
                    : (string) json_encode($field->valor, JSON_UNESCAPED_UNICODE);
                $out[] = "- `$campo`: ".mb_substr($value, 0, 500)." [{$field->fonte->value}]";
            }
        }

        $media = $this->mediaBrief($execution->conversation_id, $turn->id);
        if ($media !== []) {
            $out[] = '';
            $out[] = '# Análises de mídia deste turno (arquivos enviados pelo cliente)';
            $out[] = 'Campos com fonte documento foram lidos do arquivo do cliente. Um impedimento documental '
                .'(baixa renda/desconto social, energia injetada/gerada) prevalece sobre a negativa do cliente e o '
                .'atendimento deve encerrar sem oferta, mesmo que o cliente diga que não possui o benefício.';
            foreach ($media as $analysis) {
                $tipo = (string) ($analysis->classification ?? 'desconhecido');
                $status = $analysis->status === MediaAnalysis::REJECTED ? 'rejeitado' : 'analisado';
                $out[] = "- Arquivo: $tipo ($status), página {$analysis->page}";
                $consensoClass = $analysis->stages['classificacao_consenso'] ?? null;
                if (is_array($consensoClass)) {
                    $out[] = '  Consenso da classificação: '.mb_substr((string) json_encode([
                        'tipo' => $consensoClass['tipo'] ?? $tipo,
                        'votos' => $consensoClass['votos'] ?? null,
                        'total' => $consensoClass['total'] ?? null,
                        'concordancia' => $consensoClass['concordancia'] ?? null,
                        'unanimidade' => $consensoClass['unanimidade'] ?? null,
                    ], JSON_UNESCAPED_UNICODE), 0, 400);
                }
                $consensoCampos = $analysis->stages['extracao']['consenso'] ?? null;
                if (is_array($consensoCampos)) {
                    $out[] = '  Consenso da extração: '.mb_substr((string) json_encode([
                        'leituras' => $consensoCampos['leituras'] ?? null,
                        'impedimentos' => $consensoCampos['impedimentos'] ?? null,
                    ], JSON_UNESCAPED_UNICODE), 0, 400);
                }
                $impedimentos = $analysis->signals['impedimentos'] ?? null;
                if (is_array($impedimentos) && $impedimentos !== []) {
                    $out[] = '  Impedimentos detectados na fatura: '.implode(', ', array_map('strval', $impedimentos));
                }
                $fields = [];
                foreach ((array) ($analysis->fields ?? []) as $name => $field) {
                    if (is_array($field) && ($field['valor'] ?? null) !== null) {
                        $fields[$name] = ['valor' => $field['valor'], 'confianca' => $field['confianca'] ?? null, 'legivel' => $field['legivel'] ?? false];
                    }
                }
                if ($fields !== []) {
                    $out[] = '  Campos lidos: '.mb_substr((string) json_encode($fields, JSON_UNESCAPED_UNICODE), 0, 3000);
                }
                if ($analysis->validations !== []) {
                    $out[] = '  Validações: '.mb_substr((string) json_encode($analysis->validations, JSON_UNESCAPED_UNICODE), 0, 1200);
                }
            }
        }

        $messages = Message::query()->where('conversation_id', $execution->conversation_id)
            ->where('created_at', '<=', $turn->finished_at ?? now())
            ->orderByDesc('created_at')->orderByDesc('seq')->orderByDesc('part')->limit(30)->get()->reverse();
        $out[] = '';
        $out[] = '# Conversa (as mensagens marcadas com ► são deste turno)';
        foreach ($messages as $m) {
            $mark = $m->turn_id === $turn->id ? '► ' : '';
            $who = $m->direction === Message::DIRECTION_OUT ? 'Atendimento' : 'Cliente';
            $out[] = "$mark$who: ".mb_substr((string) $m->content, 0, 2000);
        }

        $out[] = '';
        $out[] = '# O que os agentes fizeram neste turno';
        $names = AgentVersion::query()->whereIn('id', ExecutionStep::query()->where('execution_id', $execution->id)->pluck('agent_version_id')->filter())
            ->pluck('name', 'id');
        foreach (ExecutionStep::query()->where('execution_id', $execution->id)->whereNotNull('agent_id')->orderBy('seq')->get() as $step) {
            $name = $names[$step->agent_version_id] ?? '?';
            $out[] = "## Passo {$step->seq}: $name".($step->kind !== 'no' ? " ({$step->kind})" : '').($step->status !== 'ok' ? ' — FALHOU' : '');
            if ($step->kind === 'consulta' && is_array($step->input)) {
                $out[] = 'Pergunta recebida: '.mb_substr((string) ($step->input['pergunta'] ?? ''), 0, 1500);
            }
            foreach ($step->tool_calls ?? [] as $call) {
                $out[] = '- Usou `'.($call['ferramenta'] ?? '?').'` com '.json_encode($call['entrada'] ?? [], JSON_UNESCAPED_UNICODE)
                    .' → '.mb_substr((string) json_encode($call['saida'] ?? null, JSON_UNESCAPED_UNICODE), 0, 2500);
            }
            if ($step->output !== null) {
                $out[] = 'Saída: '.mb_substr((string) json_encode($step->output, JSON_UNESCAPED_UNICODE), 0, 4000);
            }
            if ($step->error !== null) {
                $out[] = 'Erro: '.mb_substr($step->error, 0, 500);
            }
        }

        return implode("\n", [...$out, ...self::memorySection($supervisor, $supervised)]);
    }

    /**
     * Análises de mídia aplicadas neste turno (sem as páginas de continuação, que só apontam para
     * a principal). Inclui valores lidos e consenso para o supervisor não confundir dado
     * documental com invenção do agente.
     *
     * @return list<MediaAnalysis>
     */
    private function mediaBrief(string $conversationId, string $turnId): array
    {
        return MediaAnalysis::query()
            ->where('conversation_id', $conversationId)
            ->where('applied_turn_id', $turnId)
            ->whereIn('status', [MediaAnalysis::ANALYZED, MediaAnalysis::REJECTED])
            ->orderBy('created_at')->orderBy('page')
            ->get()
            ->filter(fn (MediaAnalysis $a) => ($a->signals['parte_de'] ?? null) === null)
            ->values()->all();
    }

    /**
     * @param  array<string, AgentVersion>  $supervised
     * @return list<string>
     */
    private static function agentsSection(array $supervised): array
    {
        $out = ['# Agentes que você supervisiona e que trabalharam neste turno'];
        foreach ($supervised as $key => $agent) {
            $out[] = "## {$agent->name} (`$key`)";
            if ($agent->role !== '') {
                $out[] = "Papel: {$agent->role}";
            }
            if (trim($agent->instructions) !== '') {
                $out[] = 'Instruções que ele recebeu: '.mb_substr(trim($agent->instructions), 0, 3000);
            }
        }

        return $out;
    }

    /**
     * Orientações da gerência para o supervisor e retornos dele que ainda valem.
     *
     * @param  array<string, AgentVersion>  $supervised
     * @return list<string>
     */
    private static function memorySection(Agent $supervisor, array $supervised): array
    {
        $out = [];
        $orders = AgentFeedback::query()->where('agent_id', $supervisor->id)->where('active', true)->whereIn('kind', AgentFeedback::GUIDING)
            ->with('fromAgent')->latest()->limit(AgentFeedback::IN_CONTEXT)->get();
        if ($orders->isNotEmpty()) {
            $out[] = '';
            $out[] = '# Orientações da gerência para você (siga nesta revisão)';
            foreach ($orders as $order) {
                $out[] = "- {$order->fromAgent->name} ({$order->kind}): {$order->text}";
            }
        }

        $previous = AgentFeedback::query()->where('from_agent_id', $supervisor->id)->where('active', true)
            ->whereIn('agent_id', array_map(fn (AgentVersion $v) => $v->agent_id, $supervised))
            ->with('agent')->orderByDesc('created_at')->limit(10)->get();
        if ($previous->isNotEmpty()) {
            $out[] = '';
            $out[] = '# Retornos seus que ainda valem (não repita o que já foi dito; cobre se o agente insistir no erro)';
            foreach ($previous as $feedback) {
                $out[] = "- Para {$feedback->agent->name} ({$feedback->kind}): {$feedback->text}";
            }
        }

        return $out;
    }

    /** Posição da mensagem (resposta do agente) na conversa de teste, ou null. */
    private static function messageIndex(AgentTestChat $chat, string $messageId): ?int
    {
        foreach ($chat->messages as $i => $m) {
            if (($m['id'] ?? null) === $messageId) {
                return ($m['role'] ?? null) === 'assistant' && ! ($m['error'] ?? false) ? $i : null;
            }
        }

        return null;
    }

    /** @param array<string, AgentVersion> $supervised */
    private function testBrief(Agent $supervisor, AgentTestChat $chat, string $messageId, array $supervised): string
    {
        $out = self::agentsSection($supervised);
        $out[] = '';
        $out[] = '# Situação';
        $out[] = '- Conversa de TESTE no painel, com o rascunho do agente: sem fluxo, sem ferramentas e sem outros agentes. Avalie a resposta como se fosse a um cliente real.';

        $index = self::messageIndex($chat, $messageId) ?? count($chat->messages) - 1;
        // A resposta revisada e a mensagem do cliente que ela responde formam o "turno".
        $turnStart = $index;
        while ($turnStart > 0 && ($chat->messages[$turnStart - 1]['role'] ?? null) !== 'assistant') {
            $turnStart--;
        }
        $out[] = '';
        $out[] = '# Conversa (as mensagens marcadas com ► são deste turno)';
        foreach (array_slice($chat->messages, 0, $index + 1, true) as $i => $m) {
            if (($m['error'] ?? false) || $i < $index - 30) {
                continue;
            }
            $mark = $i >= $turnStart ? '► ' : '';
            $who = ($m['role'] ?? '') === 'user' ? 'Cliente' : (($m['origin'] ?? null) === 'supervisao' ? 'Atendimento (correção da supervisão)' : 'Atendimento');
            $attachment = is_array($m['attachment'] ?? null) ? ' [anexou '.($m['attachment']['kind'] ?? 'arquivo').': '.($m['attachment']['name'] ?? '').']' : '';
            $out[] = "$mark$who:$attachment ".mb_substr((string) ($m['text'] ?? ''), 0, 2000);
        }

        return implode("\n", [...$out, ...self::memorySection($supervisor, $supervised)]);
    }

    /**
     * A correção entra na conversa de teste, logo depois da resposta revisada. Se a pessoa já
     * mandou outra mensagem, não entra (chegaria fora de contexto), como num atendimento real.
     *
     * @param  list<string>  $messages
     */
    private function appendTestCorrection(AgentTestChat $chat, string $messageId, Agent $supervisor, array $messages): string
    {
        $fresh = AgentTestChat::query()->whereKey($chat->id)->lockForUpdate()->first();
        $index = $fresh !== null ? self::messageIndex($fresh, $messageId) : null;
        if ($fresh === null || $index === null) {
            return SupervisionReview::CORRECTION_LATE;
        }
        foreach (array_slice($fresh->messages, $index + 1) as $later) {
            if (($later['role'] ?? null) === 'user') {
                return SupervisionReview::CORRECTION_LATE;
            }
        }
        $now = now()->toIso8601String();
        $added = array_map(fn (string $text) => ['id' => (string) Str::uuid7(), 'role' => 'assistant', 'text' => $text, 'origin' => 'supervisao',
            'from' => $supervisor->name, 'at' => $now], $messages);
        $fresh->messages = array_slice([...$fresh->messages, ...$added], -AgentTestChat::MAX_MESSAGES);
        $fresh->save();

        return SupervisionReview::CORRECTION_SENT;
    }

    /**
     * Envia ao cliente a correção, como continuação do atendimento. Se a conversa já seguiu (outro
     * turno começou), não envia: a mensagem chegaria fora de contexto.
     *
     * @param  list<string>  $messages
     */
    private function sendCorrection(Turn $turn, array $messages): string
    {
        $conversation = Conversation::query()->whereKey($turn->conversation_id)->lockForUpdate()->firstOrFail();
        $newer = Turn::query()->where('conversation_id', $conversation->id)->where('dry_run', false)->whereKeyNot($turn->id)
            ->where('created_at', '>', $turn->created_at)->exists();
        if ($newer) {
            return SupervisionReview::CORRECTION_LATE;
        }
        $now = now();
        foreach ($messages as $i => $text) {
            Message::create([
                'conversation_id' => $conversation->id,
                'part' => $i + 1,
                'direction' => Message::DIRECTION_OUT,
                'role' => 'ane',
                'content' => $text,
                'received_at' => $now,
                'shadow' => $turn->shadow,
            ]);
        }
        $conversation->last_outbound_at = $now;
        $conversation->save();
        $state = $this->states->load($conversation);
        $this->outbox->write($conversation, Delivery::EVENT_RESPONSE_READY, [
            'in_reply_to' => [],
            'messages' => array_map(fn (string $text, int $i) => ['seq' => $i + 1, 'type' => 'text', 'text' => $text, 'delay_ms' => 0], $messages, array_keys($messages)),
            'actions' => [],
            'state' => ['etapa' => $state->etapa(), 'status' => $conversation->status->value],
            'origin' => 'supervisao',
        ], null, $turn->shadow);

        return SupervisionReview::CORRECTION_SENT;
    }
}
