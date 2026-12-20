<?php

namespace App\Domain\Ai\Providers\Drivers;

use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Contracts\ChatDriver;
use App\Domain\Ai\Providers\ModelInfo;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use Closure;

/**
 * API Chat Completions (formato da OpenAI), usada pelo OpenRouter e por qualquer serviço compatível
 * (OpenCode, Ollama, LM Studio, vLLM...). Diferenças do OpenRouter: parâmetro `reasoning`,
 * `reasoning_details` devolvidos no laço de ferramentas, custo informado no `usage`, preços no catálogo.
 */
final class OpenAiCompatibleDriver implements ChatDriver
{
    use HttpStreaming;

    public function chat(ProviderConnection $connection, string $model, ChatRequest $request, Capabilities $caps, ?Closure $onEvent = null): ChatResult
    {
        $openRouter = $connection->type === ProviderType::OpenRouter;
        $provider = $connection->type->value;
        $payload = $this->payload($model, $request, $caps, $openRouter, $provider);

        $response = $this->sendWithRetry(
            fn () => $this->client($connection->apiKey(), (string) $connection->baseUrl(), $this->headers($connection), stream: true, timeoutS: $request->timeoutS)->post('/chat/completions', $payload),
            $connection->type->label(),
        );

        $text = '';
        $reasoning = '';
        $reasoningDetails = [];
        /** @var array<int, array{id: string, name: string, arguments: string}> $calls */
        $calls = [];
        $finish = null;
        $usage = [];
        $responseModel = $model;
        $requestId = null;

        foreach (SseStream::events($response->toPsrResponse()->getBody(), $request->timeoutS !== null ? microtime(true) + $request->timeoutS : null) as $sse) {
            if ($sse['data'] === '[DONE]') {
                break;
            }
            $chunk = json_decode($sse['data'], true);
            if (! is_array($chunk)) {
                continue;
            }
            if (isset($chunk['error'])) {
                $message = data_get($chunk, 'error.message', 'falha na geração');
                throw new LlmException($connection->type->label().': '.(is_string($message) ? $message : 'falha na geração'));
            }
            $requestId ??= isset($chunk['id']) ? (string) $chunk['id'] : null;
            $responseModel = (string) ($chunk['model'] ?? $responseModel);
            if (isset($chunk['usage']) && is_array($chunk['usage'])) {
                $usage = $chunk['usage'];
            }

            $choice = (array) ($chunk['choices'][0] ?? []);
            $delta = (array) ($choice['delta'] ?? []);
            if (isset($choice['finish_reason'])) {
                $finish = (string) $choice['finish_reason'];
            }

            $content = $delta['content'] ?? null;
            if (is_string($content) && $content !== '') {
                $text .= $content;
                $onEvent?->__invoke(new ChatEvent(ChatEvent::TEXT, $content));
            }
            $thought = $delta['reasoning'] ?? $delta['reasoning_content'] ?? null;
            if (is_string($thought) && $thought !== '') {
                $reasoning .= $thought;
                $onEvent?->__invoke(new ChatEvent(ChatEvent::REASONING, $thought));
            }
            foreach ((array) ($delta['reasoning_details'] ?? []) as $detail) {
                $reasoningDetails[] = $detail;
            }
            foreach ((array) ($delta['tool_calls'] ?? []) as $part) {
                $index = (int) ($part['index'] ?? 0);
                $calls[$index] ??= ['id' => '', 'name' => '', 'arguments' => ''];
                $calls[$index]['id'] .= (string) ($part['id'] ?? '');
                $calls[$index]['name'] .= (string) data_get($part, 'function.name', '');
                $calls[$index]['arguments'] .= (string) data_get($part, 'function.arguments', '');
            }
        }

        ksort($calls);
        $toolCalls = [];
        foreach ($calls as $i => $call) {
            $toolCall = new ToolCall($call['id'] !== '' ? $call['id'] : 'call_'.$i, $call['name'], self::decodeArguments($call['arguments']));
            $toolCalls[] = $toolCall;
            $onEvent?->__invoke(new ChatEvent(ChatEvent::TOOL_CALL, toolCall: $toolCall));
        }

        $stop = match (true) {
            $toolCalls !== [] => ChatResult::STOP_TOOL_USE,
            $finish === 'length' => ChatResult::STOP_MAX_TOKENS,
            $finish === 'content_filter' => ChatResult::STOP_REFUSAL,
            default => ChatResult::STOP_END,
        };

        $providerCost = data_get($usage, 'cost'); // OpenRouter: custo em USD (créditos)

        return new ChatResult(
            text: $text,
            reasoning: trim($reasoning),
            toolCalls: $toolCalls,
            usage: new ChatUsage(
                input: (int) ($usage['prompt_tokens'] ?? 0),
                cachedRead: (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0),
                cacheWrite: (int) data_get($usage, 'prompt_tokens_details.cache_write_tokens', 0),
                output: (int) ($usage['completion_tokens'] ?? 0),
                reasoning: (int) data_get($usage, 'completion_tokens_details.reasoning_tokens', 0),
            ),
            stopReason: $stop,
            model: $responseModel,
            requestId: $requestId,
            raw: $reasoningDetails !== [] ? ['provider' => $provider, 'content' => $reasoningDetails] : null,
            costMicros: is_numeric($providerCost) ? (int) round((float) $providerCost * 1_000_000) : null,
        );
    }

    /** @return array<string, mixed> */
    public function payload(string $model, ChatRequest $request, Capabilities $caps, bool $openRouter, string $provider): array
    {
        $messages = [['role' => 'system', 'content' => $request->system]];
        foreach ($request->messages as $message) {
            $messages[] = $this->message($message, $caps, $provider);
        }

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
            'stream_options' => ['include_usage' => true],
            'max_tokens' => $request->maxOutputTokens,
        ];

        if ($request->tools !== [] && $caps->tools) {
            $payload['tools'] = array_map(fn ($tool) => [
                'type' => 'function',
                'function' => ['name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->parameters],
            ], $request->tools);
        }
        if ($request->outputSchema !== null && $caps->structuredOutput) {
            $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => $request->schemaName, 'schema' => $request->outputSchema, 'strict' => true]];
        }
        if ($caps->reasoning) {
            if ($openRouter) {
                $reasoning = ['exclude' => ! $request->showReasoning];
                if ($caps->effort && $request->effort !== null) {
                    $reasoning['effort'] = in_array($request->effort, ['xhigh', 'max'], true) ? 'high' : $request->effort;
                }
                $payload['reasoning'] = $reasoning;
                $payload['usage'] = ['include' => true];
            } elseif ($caps->effort && $request->effort !== null) {
                $payload['reasoning_effort'] = in_array($request->effort, ['xhigh', 'max'], true) ? 'high' : $request->effort;
            }
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function message(ChatMessage $message, Capabilities $caps, string $provider): array
    {
        if ($message->role === 'tool') {
            return ['role' => 'tool', 'tool_call_id' => (string) $message->toolCallId, 'content' => $message->text];
        }

        if ($message->role === 'assistant') {
            $out = ['role' => 'assistant', 'content' => $message->text];
            if ($message->toolCalls !== []) {
                $out['tool_calls'] = array_map(fn (ToolCall $call) => [
                    'id' => $call->id,
                    'type' => 'function',
                    'function' => ['name' => $call->name, 'arguments' => json_encode((object) $call->arguments, JSON_UNESCAPED_UNICODE)],
                ], $message->toolCalls);
            }
            $details = $message->rawFor($provider);
            if ($details !== null) {
                $out['reasoning_details'] = $details;
            }

            return $out;
        }

        if ($message->images === []) {
            return ['role' => 'user', 'content' => $message->text];
        }
        if (! $caps->vision) {
            throw new LlmException('O modelo não aceita imagens (capacidade "Imagens" desligada).', retryable: false);
        }
        $parts = $message->text !== '' ? [['type' => 'text', 'text' => $message->text]] : [];
        foreach ($message->images as $image) {
            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $image['data_uri'], 'detail' => $image['detail'] ?? 'auto']];
        }

        return ['role' => 'user', 'content' => $parts];
    }

    /** @return array<string, string> */
    private function headers(ProviderConnection $connection): array
    {
        if ($connection->type !== ProviderType::OpenRouter) {
            return [];
        }

        // Identificação opcional do app no OpenRouter (sem dados do usuário).
        return ['X-Title' => (string) config('app.name')];
    }

    public function models(ProviderConnection $connection): array
    {
        $response = $this->sendWithRetry(
            fn () => $this->client($connection->apiKey(), (string) $connection->baseUrl(), $this->headers($connection))->get('/models'),
            $connection->type->label(),
        );

        $models = [];
        foreach ((array) ($response->json('data') ?? $response->json('models') ?? []) as $row) {
            if (! is_array($row) || ! isset($row['id'])) {
                continue;
            }
            $id = (string) $row['id'];
            $params = array_map('strval', (array) ($row['supported_parameters'] ?? []));
            $modalities = array_map('strval', (array) data_get($row, 'architecture.input_modalities', []));
            $known = $params !== [];

            $models[] = new ModelInfo(
                id: $id,
                label: (string) ($row['name'] ?? $id),
                capabilities: (new Capabilities(
                    tools: ! $known || in_array('tools', $params, true),
                    vision: in_array('image', $modalities, true),
                    structuredOutput: in_array('structured_outputs', $params, true) || in_array('response_format', $params, true),
                    reasoning: in_array('reasoning', $params, true) || in_array('include_reasoning', $params, true),
                    effort: in_array('reasoning', $params, true),
                ))->toArray(),
                contextWindow: isset($row['context_length']) ? (int) $row['context_length'] : null,
                maxOutputTokens: data_get($row, 'top_provider.max_completion_tokens') !== null ? (int) data_get($row, 'top_provider.max_completion_tokens') : null,
                prices: array_filter([
                    'input' => self::perTokenToMicrosPerMtok(data_get($row, 'pricing.prompt')),
                    'cached_input' => self::perTokenToMicrosPerMtok(data_get($row, 'pricing.input_cache_read')),
                    'cache_write' => self::perTokenToMicrosPerMtok(data_get($row, 'pricing.input_cache_write')),
                    'output' => self::perTokenToMicrosPerMtok(data_get($row, 'pricing.completion')),
                ], fn ($v) => $v !== null),
            );
        }
        usort($models, fn (ModelInfo $a, ModelInfo $b) => strcmp($a->id, $b->id));

        return $models;
    }

    /** OpenRouter informa USD por token (texto): vira micro-USD por milhão de tokens. */
    private static function perTokenToMicrosPerMtok(mixed $value): ?int
    {
        if (! is_numeric($value) || (float) $value < 0) {
            return null;
        }

        return (int) round((float) $value * 1_000_000 * 1_000_000);
    }
}
