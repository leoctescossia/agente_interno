<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Supervision\PromptLocks;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Llm\LlmException;

/**
 * Executa um agente: prompt da versão publicada + contrato de saída, contexto compartilhado,
 * ferramentas (laço limitado), nova tentativa quando a saída não segue o contrato e o modelo de
 * contingência quando o principal falha. Cada execução vira um passo gravado e transmitido.
 */
final class AgentRunner
{
    public function __construct(
        private readonly ChatGateway $gateway,
        private readonly ToolRunner $tools,
        private readonly ImpedimentGuard $guard,
    ) {}

    /** @throws ExecutionError */
    public function run(RunState $run, LoadedAgent $agent, string $kind = 'no', ?string $feedback = null): AgentOutput
    {
        $transfers = $run->linkedAgents($agent, 'transferencia');
        $consults = $run->linkedAgents($agent, 'consulta');
        $contract = OutputContract::build($run->graph, $transfers, $consults);
        $system = trim(PromptLocks::strip($agent->version->prompt))."\n\n".$contract['instructions'];
        $run->prompts[] = PromptLocks::strip($agent->version->prompt);

        $input = ContextBuilder::forAgent($run, $agent);
        if ($feedback !== null) {
            $input .= "\n\n# Correção pedida pelo sistema\n$feedback";
        }
        $transferKeys = array_map(fn (LoadedAgent $a) => $a->key(), $transfers);

        $step = $run->recorder->startStep([
            'node_id' => $agent->nodeId,
            'node_type' => 'agente',
            'kind' => $kind,
            'agent_id' => $agent->agent->id,
            'agent_version_id' => $agent->version->exists ? $agent->version->id : null,
            'provider_model_id' => $agent->model->id,
            'input' => ['contexto' => $input],
        ]);
        $run->steps++;

        $models = $agent->fallback !== null ? [$agent->model, $agent->fallback] : [$agent->model];
        $lastError = null;
        foreach ($models as $i => $model) {
            if ($i > 0) {
                $run->recorder->event('agent.fallback', ['step_id' => $step->id, 'agent' => $agent->key(), 'model' => $model->label, 'error' => $lastError]);
            }
            try {
                [$output, $calls] = $this->converse($run, $agent, $model, $step, $system, $input, $contract['schema'], $consults, $transferKeys);
                $output = $this->guard->guard($run, ClientTextCapture::apply($run, $output));
                $this->finish($run, $step, $model, $calls, output: $output);

                return $output;
            } catch (LlmException $e) {
                $lastError = $e->getMessage();
            } catch (ExecutionError $e) {
                if ($e->reason === ExecutionError::INVALID_OUTPUT && $this->guard->noticeDue($run)) {
                    return $this->notice($run, $agent, $step, $model, $e->getMessage());
                }
                $this->finish($run, $step, $model, [], error: $e->getMessage());

                throw $e;
            }
        }

        if ($this->guard->noticeDue($run)) {
            return $this->notice($run, $agent, $step, $agent->model, (string) $lastError);
        }
        $this->finish($run, $step, $agent->model, [], error: (string) $lastError);

        throw new ExecutionError(ExecutionError::AGENT_FAILED, "{$agent->name()} falhou: $lastError", $agent->nodeId);
    }

    /** O agente falhou, mas a conta tem impedimento a avisar: a mensagem padrão sai do mesmo jeito (D-153). */
    private function notice(RunState $run, LoadedAgent $agent, ExecutionStep $step, ProviderModel $model, string $error): AgentOutput
    {
        $run->recorder->event('impedimento.sem_agente', ['step_id' => $step->id, 'agent' => $agent->key(), 'error' => $error]);
        $output = $this->guard->guard($run, $this->guard->fallback($run));
        $this->finish($run, $step, $model, [], output: $output);

        return $output;
    }

    /** Consulta (agente como ferramenta): resposta em texto para quem perguntou, sem ferramentas. */
    public function consult(RunState $run, LoadedAgent $from, LoadedAgent $target, string $question): string
    {
        $run->checkGuards($target->nodeId);
        $input = ContextBuilder::forAgent($run, $target, $from->name(), $question);
        $step = $run->recorder->startStep([
            'node_id' => $target->nodeId,
            'node_type' => 'agente',
            'kind' => 'consulta',
            'agent_id' => $target->agent->id,
            'agent_version_id' => $target->version->exists ? $target->version->id : null,
            'provider_model_id' => $target->model->id,
            'input' => ['de' => $from->key(), 'pergunta' => $question],
        ]);
        $run->steps++;
        $run->recorder->event('agent.mention', ['step_id' => $step->id, 'from' => $from->key(), 'to' => $target->key(), 'text' => $question]);

        $error = 'falha';
        foreach ($target->fallback !== null ? [$target->model, $target->fallback] : [$target->model] as $model) {
            try {
                $result = $this->call($run, $target, $model, $step, new ChatRequest(
                    system: trim(PromptLocks::strip($target->version->prompt)),
                    messages: [ChatMessage::user($input)],
                    effort: $this->effort($target, $model),
                    showReasoning: $target->version->show_reasoning,
                    maxOutputTokens: min($target->version->max_output_tokens, 4096),
                    cacheKey: 'agente:'.($target->version->exists ? $target->version->id : 'rascunho-'.$target->agent->id),
                ));
                $answer = trim($result->text);
                $step->reasoning = $result->reasoning !== '' ? $result->reasoning : null;
                $step->input_tokens = $result->usage->input;
                $step->output_tokens = $result->usage->output;
                $this->finish($run, $step, $model, [], output: null, text: $answer, result: $result);
                $run->timeline[] = ['de' => $target->key(), 'tipo' => 'resposta a '.$from->name(), 'texto' => $answer];

                return $answer;
            } catch (LlmException $e) {
                $error = $e->getMessage();
            }
        }

        $this->finish($run, $step, $target->model, [], error: $error);

        return "Não foi possível consultar {$target->name()} agora.";
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<LoadedAgent>  $consults
     * @param  list<string>  $transferKeys
     * @return array{0: AgentOutput, 1: list<array<string, mixed>>}
     *
     * @throws LlmException|ExecutionError
     */
    private function converse(RunState $run, LoadedAgent $agent, ProviderModel $model, ExecutionStep $step, string $system, string $input,
        array $schema, array $consults, array $transferKeys): array
    {
        $caps = $model->caps();
        $tools = $caps->tools ? $this->tools($run, $agent, $consults) : [];
        $request = new ChatRequest(
            system: $system,
            messages: [ChatMessage::user($input)],
            tools: array_values(array_map(fn (array $t) => $t['tool'], $tools)),
            outputSchema: $schema,
            schemaName: 'saida_agente',
            effort: $this->effort($agent, $model),
            showReasoning: $agent->version->show_reasoning,
            maxOutputTokens: $agent->version->max_output_tokens,
            cacheKey: 'agente:'.($agent->version->exists ? $agent->version->id : 'rascunho-'.$agent->agent->id),
        );

        $calls = [];
        $usage = new ChatUsage;
        $cost = 0;
        $latency = 0;
        $reasoning = [];
        $formatRetries = (int) $run->params->get('agente.tentativas_formato');
        $toolRounds = (int) $run->params->get('agente.max_rodadas_ferramentas');

        while (true) {
            $result = $this->call($run, $agent, $model, $step, $request);
            $usage = $usage->plus($result->usage);
            $cost += (int) $result->costMicros;
            $latency += $result->latencyMs;
            if ($result->reasoning !== '') {
                $reasoning[] = $result->reasoning;
            }
            $step->forceFill([
                'reasoning' => $reasoning !== [] ? implode("\n\n", $reasoning) : null,
                'input_tokens' => $usage->input,
                'output_tokens' => $usage->output,
                'cost_micros' => $cost,
                'latency_ms' => $latency,
            ]);

            if ($result->toolCalls !== [] && $toolRounds > 0) {
                $toolRounds--;
                $messages = [...$request->messages, $result->asMessage()];
                foreach ($result->toolCalls as $call) {
                    $run->recorder->event('tool.called', ['step_id' => $step->id, 'agent' => $agent->key(), 'tool' => $call->name, 'input' => $call->arguments]);
                    $handler = $tools[$call->name]['run'] ?? null;
                    $output = $handler !== null ? $handler($call->arguments) : ['erro' => 'ferramenta indisponível'];
                    $calls[] = ['ferramenta' => $call->name, 'entrada' => $call->arguments, 'saida' => $output];
                    $messages[] = ChatMessage::toolResult($call->id, (string) json_encode($output, JSON_UNESCAPED_UNICODE), isset($output['erro']));
                }
                $request = $request->withMessages($messages);

                continue;
            }

            $json = $result->json();
            // A mensagem padrão do impedimento substitui o texto do agente: `mensagens` vazia é aceitável aqui.
            if ($json !== null && array_filter((array) ($json['mensagens'] ?? [])) === [] && $this->guard->noticeDue($run)) {
                $json['mensagens'] = ['(mensagem padrão do sistema)'];
            }
            $parsed = $json !== null ? AgentOutput::parse($json, $run->graph, $transferKeys) : 'A resposta não é um objeto JSON.';
            if ($parsed instanceof AgentOutput) {
                return [$parsed, $calls];
            }
            if ($formatRetries-- <= 0) {
                throw new ExecutionError(ExecutionError::INVALID_OUTPUT, "{$agent->name()} não seguiu o formato: $parsed", $agent->nodeId);
            }
            $run->recorder->event('agent.retry', ['step_id' => $step->id, 'agent' => $agent->key(), 'reason' => $parsed]);
            $request = $request->withMessages([
                ...$request->messages,
                $result->asMessage(),
                ChatMessage::user("Sua resposta não seguiu o formato: $parsed Responda de novo, só com o objeto JSON."),
            ]);
        }
    }

    /** @throws LlmException|ExecutionError */
    private function call(RunState $run, LoadedAgent $agent, ProviderModel $model, ExecutionStep $step, ChatRequest $request): ChatResult
    {
        $run->checkGuards($agent->nodeId);
        $result = $this->gateway->chat(
            $model,
            $request,
            new ChatCallContext('agente:'.$agent->key(), 'agente', $run->turn->conversation->id, $run->turn->turn->id),
            function (ChatEvent $event) use ($run, $step): void {
                match ($event->type) {
                    ChatEvent::REASONING => $run->recorder->delta($step, 'thinking.delta', $event->delta),
                    ChatEvent::TEXT => $run->recorder->delta($step, 'message.delta', $event->delta),
                    default => null,
                };
            },
        );
        $run->addCost($result->costMicros);

        return $result;
    }

    /**
     * Ferramentas do agente (só as que ele tem e que fazem sentido no fluxo).
     *
     * @param  list<LoadedAgent>  $consults
     * @return array<string, array{tool: ChatTool, run: \Closure(array<string, mixed>): array<string, mixed>}>
     */
    private function tools(RunState $run, LoadedAgent $agent, array $consults): array
    {
        $enabled = $agent->version->tools;
        $tools = [];
        if (in_array('base_conhecimento', $enabled, true)) {
            $properties = ['consulta' => ['type' => 'string', 'description' => 'A dúvida, em poucas palavras.']];
            $tags = KnowledgeDocument::tagsInUse(40);
            if ($tags !== []) {
                // Etiquetas da base (D-130): o agente pode restringir a busca quando souber o assunto.
                $properties['etiquetas'] = ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => $tags],
                    'description' => 'Opcional: busca só em documentos com alguma destas etiquetas. Deixe vazio se não tiver certeza.'];
            }
            $tools['base_conhecimento'] = [
                'tool' => new ChatTool('base_conhecimento', 'Busca trechos aprovados da base de conhecimento da empresa. Use para dúvidas sobre produtos, regras e processos; responda só com o que vier nos trechos.', [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['consulta'],
                    'properties' => $properties,
                ]),
                'run' => function (array $input) use ($run): array {
                    $categories = $run->params->get('conhecimento.categorias');
                    $result = $this->tools->run(KnowledgeSearchTool::NAME, [
                        'consulta' => mb_substr((string) ($input['consulta'] ?? ''), 0, 1000),
                        'categorias' => is_array($categories) ? array_values($categories) : null,
                        'etiquetas' => is_array($input['etiquetas'] ?? null) ? array_values($input['etiquetas']) : null,
                    ], $run->tools);

                    return $result->ok ? $result->output : ['erro' => $result->error];
                },
            ];
        }
        if (in_array('dados_cliente', $enabled, true)) {
            $tools['dados_cliente'] = [
                'tool' => new ChatTool('dados_cliente', 'Lê os dados do cliente já registrados (com a origem de cada um).', [
                    'type' => 'object', 'additionalProperties' => false, 'properties' => (object) [],
                ]),
                'run' => function () use ($run): array {
                    $out = [];
                    foreach ($run->graph->fields() as $field) {
                        $value = $run->ws->field($field['key']);
                        $out[$field['key']] = $value?->toArray();
                    }

                    return ['dados' => $out];
                },
            ];
        }
        if (in_array('analise_midia', $enabled, true)) {
            $tools['analise_midia'] = [
                'tool' => new ChatTool('analise_midia', 'Resultado da análise dos arquivos (faturas, documentos) recebidos neste turno.', [
                    'type' => 'object', 'additionalProperties' => false, 'properties' => (object) [],
                ]),
                'run' => fn () => ['arquivos' => $run->media],
            ];
        }
        $consult = $run->consult;
        if ($consults !== [] && $consult !== null) {
            $tools['consultar_agente'] = [
                'tool' => new ChatTool('consultar_agente', 'Pergunta algo a outro agente da equipe e recebe a resposta dele.', OutputContract::consultTool($consults)),
                'run' => function (array $input) use ($consult, $agent): array {
                    $answer = $consult($agent, (string) ($input['agente'] ?? ''), (string) ($input['pergunta'] ?? ''));

                    return ['resposta' => $answer];
                },
            ];
        }

        return $tools;
    }

    /** @return 'low'|'medium'|'high'|'xhigh'|'max'|null */
    private function effort(LoadedAgent $agent, ProviderModel $model): ?string
    {
        if (! $model->caps()->effort) {
            return null;
        }

        return match ($agent->version->effort) {
            'low' => 'low',
            'medium' => 'medium',
            'high' => 'high',
            'xhigh' => 'xhigh',
            'max' => 'max',
            default => null,
        };
    }

    /** @param list<array<string, mixed>> $calls */
    private function finish(RunState $run, ExecutionStep $step, ProviderModel $model, array $calls, ?AgentOutput $output = null,
        ?string $error = null, ?string $text = null, ?ChatResult $result = null): void
    {
        $run->recorder->finishStep($step, [
            'status' => $error === null ? 'ok' : 'erro',
            'provider_model_id' => $model->id,
            'output' => $output?->toArray() ?? ($text !== null ? ['resposta' => $text] : null),
            'tool_calls' => $calls !== [] ? $calls : null,
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            ...($result !== null ? ['cost_micros' => (int) $result->costMicros, 'latency_ms' => $result->latencyMs] : []),
        ]);
    }
}
