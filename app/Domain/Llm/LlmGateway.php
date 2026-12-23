<?php

namespace App\Domain\Llm;

use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\ReaderModels;
use Illuminate\Support\Facades\Log;

/**
 * Ponto único de chamada ao modelo: slot → modelo (com contingência), disjuntor e
 * registro de TODA chamada em llm_calls (tokens, cache, custo, latência, erro).
 */
final class LlmGateway
{
    public function __construct(
        private readonly LlmProvider $provider,
        private readonly CircuitBreaker $breaker,
        private readonly CostMeter $costs,
        private readonly ChatGateway $chat,
        private readonly ReaderModels $readers,
    ) {}

    /** @throws LlmException */
    public function call(LlmRequest $request, LlmCallContext $context): LlmResponse
    {
        // D-165: leitura de imagens e PDFs pelo modelo que a empresa escolheu (ex.: Claude do plano).
        if ($request->slot === 'media' && ($chosen = $this->readers->image()) !== null) {
            return $this->callChosen($chosen, $request, $context);
        }
        $slot = (array) config('ane.llm.slots.'.$request->slot);
        $models = array_values(array_filter([$slot['model'] ?? null, $slot['fallback'] ?? null]));
        if ($models === []) {
            throw new LlmException("Slot de modelo sem configuração: {$request->slot}", retryable: false);
        }

        $last = null;
        foreach ($models as $attempt => $model) {
            if ($this->breaker->isOpen($model)) {
                $last = new LlmException("Disjuntor aberto para $model.");

                continue;
            }

            $started = hrtime(true);
            try {
                $response = $this->provider->generate($request, $model);
            } catch (LlmException $e) {
                $this->record($request, $context, $model, null, $started, $attempt + 1, $e->getMessage());
                if ($e->retryable) {
                    $this->breaker->recordFailure($model);
                }
                Log::warning('llm.falha', ['slot' => $request->slot, 'modelo' => $model, 'erro' => $e->getMessage()]);
                $last = $e;

                continue;
            }

            $this->breaker->recordSuccess($model);
            $this->record($request, $context, $model, $response, $started, $attempt + 1, null);

            return $response;
        }

        throw $last;
    }

    /**
     * Embeddings (slot de conhecimento). Também registrado em llm_calls, com custo.
     *
     * @param  list<string>  $texts
     *
     * @throws LlmException
     */
    public function embed(array $texts, string $purpose, LlmCallContext $context): EmbeddingResponse
    {
        $model = (string) config('ane.llm.embeddings.model');
        if ($this->breaker->isOpen($model)) {
            throw new LlmException("Disjuntor aberto para $model.");
        }

        $started = hrtime(true);
        $request = new LlmRequest('knowledge', $purpose, []);
        try {
            $response = $this->provider->embed($texts, $model, (int) config('ane.llm.embeddings.dimensions'));
        } catch (LlmException $e) {
            if ($e->retryable) {
                $this->breaker->recordFailure($model);
            }
            $this->record($request, $context, $model, null, $started, 1, $e->getMessage());
            throw $e;
        }

        $this->breaker->recordSuccess($model);
        $this->record($request, $context, $model, new LlmResponse('', null, $response->model, $response->inputTokens), $started, 1, null);

        return $response;
    }

    /**
     * Transcrição de áudio (D-158). Cobrada por minuto, não por tokens: o custo sai da duração informada.
     * O preço configurado só vale para o modelo padrão na OpenAI; em outros, o custo fica sem valor (D-165).
     *
     * @throws LlmException
     */
    public function transcribe(string $audio, string $filename, LlmCallContext $context): TranscriptionResponse
    {
        $choice = $this->readers->audio();
        $connection = $choice['connection'] ?? null;
        $default = (string) config('ane.media.audio.model');
        $model = $choice['model'] ?? $default;
        $breakerKey = $connection !== null ? 'conn:'.$connection->id.':'.$model : $model;
        if ($this->breaker->isOpen($breakerKey)) {
            throw new LlmException("Disjuntor aberto para $model.");
        }

        $started = hrtime(true);
        $request = new LlmRequest('media', 'midia.transcricao', []);
        try {
            $response = $this->provider->transcribe($audio, $filename, $model, $connection);
        } catch (LlmException $e) {
            if ($e->retryable) {
                $this->breaker->recordFailure($breakerKey);
            }
            $this->record($request, $context, $model, null, $started, 1, $e->getMessage());
            throw $e;
        }

        $this->breaker->recordSuccess($breakerKey);
        $priced = $response->seconds !== null && $model === $default && ($connection === null || $connection->type === ProviderType::OpenAi);
        $cost = $priced ? (int) round($response->seconds / 60 * (int) config('ane.media.audio.price_per_minute_micros')) : null;
        $this->record($request, $context, $model, new LlmResponse('', null, $response->model), $started, 1, null, fn () => $cost);

        return $response;
    }

    /**
     * O pedido de mídia num modelo do painel. O ChatGateway aplica capacidades, disjuntor, custo e registro.
     *
     * @throws LlmException
     */
    private function callChosen(ProviderModel $model, LlmRequest $request, LlmCallContext $context): LlmResponse
    {
        $system = $messages = [];
        foreach ($request->messages as $message) {
            match ($message['role']) {
                'system' => $system[] = $message['text'],
                'user' => $messages[] = ChatMessage::user($message['text']),
                'assistant' => $messages[] = ChatMessage::assistant($message['text']),
            };
        }
        if ($request->images !== []) {
            $last = array_pop($messages);
            $messages[] = ChatMessage::user($last->text ?? '', $request->images);
        }

        $result = $this->chat->chat($model, new ChatRequest(
            system: implode("\n\n", $system),
            messages: $messages,
            outputSchema: $request->schema,
            schemaName: $request->schemaName ?? 'saida',
            showReasoning: false,
            maxOutputTokens: $request->maxOutputTokens ?? (int) config('ane.llm.slots.'.$request->slot.'.max_output_tokens', 1000),
            cacheKey: $request->cacheKey !== null ? PromptCacheKey::fit($request->cacheKey) : null,
        ), new ChatCallContext($request->purpose, $request->slot, $context->conversationId, $context->turnId,
            $context->mediaAnalysisId, $request->promptVersionIds));

        $json = null;
        if ($request->schema !== null) {
            $json = $result->json() ?? throw new LlmException('Saída estruturada não é JSON válido.', invalidOutput: true);
        }

        return new LlmResponse($result->text, $json, $result->model, $result->usage->input, $result->usage->cachedRead,
            $result->usage->output, $result->usage->reasoning, $result->requestId);
    }

    /** @param (\Closure(): (int|null))|null $cost custo próprio, quando não é por tokens */
    private function record(LlmRequest $request, LlmCallContext $context, string $model, ?LlmResponse $response, int|float $started, int $attempt, ?string $error, ?\Closure $cost = null): void
    {
        LlmCall::create([
            'conversation_id' => $context->conversationId,
            'turn_id' => $context->turnId,
            'media_analysis_id' => $context->mediaAnalysisId,
            'slot' => $request->slot,
            'purpose' => $request->purpose,
            'model' => $response->model ?? $model,
            'prompt_versions' => $request->promptVersionIds,
            'input_tokens' => $response->inputTokens ?? 0,
            'cached_tokens' => $response->cachedTokens ?? 0,
            'output_tokens' => $response->outputTokens ?? 0,
            'reasoning_tokens' => $response->reasoningTokens ?? 0,
            'cost_micros' => $response !== null ? ($cost !== null ? $cost() : $this->costs->cost($response, $model)) : null,
            'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'attempt' => $attempt,
            'status' => $error === null ? 'ok' : 'error',
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            'provider_request_id' => $response?->providerRequestId,
        ]);
    }
}
