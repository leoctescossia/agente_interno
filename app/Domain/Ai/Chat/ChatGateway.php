<?php

namespace App\Domain\Ai\Chat;

use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Team\AgentPresence;
use App\Domain\Llm\CircuitBreaker;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ponto único de chamada aos modelos da plataforma de agentes: aplica as capacidades do modelo,
 * o disjuntor por conexão+modelo, mede latência e custo e registra cada chamada em llm_calls.
 */
final class ChatGateway
{
    public function __construct(private readonly DriverRegistry $drivers, private readonly CircuitBreaker $breaker) {}

    /**
     * @param  (Closure(ChatEvent): void)|null  $onEvent
     *
     * @throws LlmException
     */
    public function chat(ProviderModel $model, ChatRequest $request, ChatCallContext $context, ?Closure $onEvent = null): ChatResult
    {
        $connection = $model->connection;
        $caps = $model->caps();
        $breakerKey = 'conn:'.$connection->id.':'.$model->model;

        if ($this->breaker->isOpen($breakerKey)) {
            throw new LlmException("Modelo {$model->label} temporariamente indisponível (muitas falhas seguidas).");
        }

        $request = $this->adapt($request, $model);
        $started = hrtime(true);
        AgentPresence::start($model->tenant_id, $context->purpose, $context->conversationId);

        try {
            $result = $this->drivers->for($connection->type)->chat($connection, $model->model, $request, $caps, $onEvent);
        } catch (Throwable $e) {
            $error = $e instanceof LlmException ? $e : new LlmException('Falha inesperada no provedor: '.$e->getMessage(), retryable: false);
            if ($error->retryable) {
                $this->breaker->recordFailure($breakerKey);
            }
            $this->record($model, $context, null, $this->elapsedMs($started), $error->getMessage());

            throw $error;
        } finally {
            AgentPresence::end($model->tenant_id, $context->purpose, $context->conversationId);
        }

        $this->breaker->recordSuccess($breakerKey);
        $latency = $this->elapsedMs($started);
        // Claude Code (plano pessoal): não há cobrança por token; o preço do catálogo é só referência.
        $cost = $connection->type->isLocalCli() ? 0 : ($model->cost($result->usage) ?? $result->costMicros);
        $result = $result->withCost($cost, $latency);
        $this->record($model, $context, $result, $latency, null);

        return $result;
    }

    /** Ajustes pelo modelo: teto de saída e JSON por instrução quando não há saída estruturada nativa. */
    private function adapt(ChatRequest $request, ProviderModel $model): ChatRequest
    {
        $changes = [];
        if ($model->max_output_tokens !== null && $request->maxOutputTokens > $model->max_output_tokens) {
            $changes['maxOutputTokens'] = $model->max_output_tokens;
        }
        if ($request->outputSchema !== null && ! $model->caps()->structuredOutput) {
            $changes['system'] = $request->system."\n\nResponda SOMENTE com um objeto JSON válido (sem texto antes ou depois) que siga este JSON Schema:\n"
                .json_encode($request->outputSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($request->tools !== [] && ! $model->caps()->tools) {
            Log::warning('ai.ferramentas_removidas', ['modelo' => $model->model]);
            $changes['tools'] = [];
        }

        return $changes === [] ? $request : $request->with($changes);
    }

    private function record(ProviderModel $model, ChatCallContext $context, ?ChatResult $result, int $latencyMs, ?string $error): void
    {
        try {
            $call = new LlmCall([
                'tenant_id' => $model->tenant_id,
                'conversation_id' => $context->conversationId,
                'turn_id' => $context->turnId,
                'media_analysis_id' => $context->mediaAnalysisId,
                'prompt_versions' => $context->promptVersionIds,
                'slot' => mb_substr($context->slot, 0, 30),
                'purpose' => mb_substr($context->purpose, 0, 60),
                'model' => mb_substr($result->model ?? $model->model, 0, 120),
                'input_tokens' => $result->usage->input ?? 0,
                'cached_tokens' => $result->usage->cachedRead ?? 0,
                'output_tokens' => $result->usage->output ?? 0,
                'reasoning_tokens' => $result->usage->reasoning ?? 0,
                'cost_micros' => $result?->costMicros,
                'latency_ms' => $latencyMs,
                'status' => $error === null ? 'ok' : 'error',
                'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
                'provider_request_id' => $result?->requestId !== null ? mb_substr($result->requestId, 0, 120) : null,
            ]);
            $call->forceFill([
                'provider' => $model->connection->type->value,
                'provider_connection_id' => $model->connection_id,
                'provider_model_id' => $model->id,
                'cache_write_tokens' => $result->usage->cacheWrite ?? 0,
            ])->save();
        } catch (Throwable $e) {
            Log::error('ai.registro_chamada_falhou', ['erro' => $e->getMessage()]);
        }
    }

    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
