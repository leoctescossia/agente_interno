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
use App\Domain\Llm\LlmException;
use App\Domain\Llm\PromptCacheKey;
use Closure;

/**
 * OpenAI Responses API com streaming. Sempre `store=false`; com raciocínio, os itens de raciocínio
 * voltam cifrados (`reasoning.encrypted_content`) e são devolvidos intactos no laço de ferramentas.
 */
final class OpenAiDriver implements ChatDriver
{
    use HttpStreaming;

    public const PROVIDER = 'openai';

    public function chat(ProviderConnection $connection, string $model, ChatRequest $request, Capabilities $caps, ?Closure $onEvent = null): ChatResult
    {
        $payload = $this->payload($model, $request, $caps);
        $response = $this->sendWithRetry(
            fn () => $this->client($connection->apiKey(), (string) $connection->baseUrl(), stream: true, timeoutS: $request->timeoutS)->post('/responses', $payload),
            'OpenAI',
        );

        $text = '';
        $reasoning = '';
        $toolCalls = [];
        $final = null;

        foreach (SseStream::events($response->toPsrResponse()->getBody(), $request->timeoutS !== null ? microtime(true) + $request->timeoutS : null) as $sse) {
            if ($sse['data'] === '[DONE]') {
                break;
            }
            $event = json_decode($sse['data'], true);
            if (! is_array($event)) {
                continue;
            }
            $type = (string) ($event['type'] ?? $sse['event'] ?? '');

            switch ($type) {
                case 'response.output_text.delta':
                    $delta = (string) ($event['delta'] ?? '');
                    $text .= $delta;
                    $onEvent?->__invoke(new ChatEvent(ChatEvent::TEXT, $delta));
                    break;
                case 'response.reasoning_summary_text.delta':
                    $delta = (string) ($event['delta'] ?? '');
                    $reasoning .= $delta;
                    $onEvent?->__invoke(new ChatEvent(ChatEvent::REASONING, $delta));
                    break;
                case 'response.reasoning_summary_part.done':
                    $reasoning .= "\n\n";
                    break;
                case 'response.output_item.done':
                    $item = (array) ($event['item'] ?? []);
                    if (($item['type'] ?? null) === 'function_call') {
                        $call = new ToolCall((string) $item['call_id'], (string) $item['name'], self::decodeArguments((string) ($item['arguments'] ?? '')));
                        $toolCalls[] = $call;
                        $onEvent?->__invoke(new ChatEvent(ChatEvent::TOOL_CALL, toolCall: $call));
                    }
                    break;
                case 'response.completed':
                case 'response.incomplete':
                    $final = (array) ($event['response'] ?? []);
                    break;
                case 'response.failed':
                case 'error':
                    $message = data_get($event, 'response.error.message') ?? data_get($event, 'error.message') ?? data_get($event, 'message') ?? 'falha';
                    throw new LlmException('OpenAI: '.(is_string($message) ? $message : 'falha na geração'));
            }
        }

        if ($final === null) {
            throw new LlmException('OpenAI: o streaming terminou sem a resposta final.');
        }

        $stop = $toolCalls !== [] ? ChatResult::STOP_TOOL_USE : ChatResult::STOP_END;
        if (($final['status'] ?? null) === 'incomplete') {
            $stop = data_get($final, 'incomplete_details.reason') === 'max_output_tokens' ? ChatResult::STOP_MAX_TOKENS : ChatResult::STOP_END;
        }
        $output = array_values((array) ($final['output'] ?? []));
        foreach ($output as $item) {
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (($part['type'] ?? null) === 'refusal') {
                    $stop = ChatResult::STOP_REFUSAL;
                    $text = (string) ($part['refusal'] ?? $text);
                }
            }
        }

        $usage = (array) ($final['usage'] ?? []);

        return new ChatResult(
            text: $text,
            reasoning: trim($reasoning),
            toolCalls: $toolCalls,
            usage: new ChatUsage(
                input: (int) ($usage['input_tokens'] ?? 0),
                cachedRead: (int) data_get($usage, 'input_tokens_details.cached_tokens', 0),
                output: (int) ($usage['output_tokens'] ?? 0),
                reasoning: (int) data_get($usage, 'output_tokens_details.reasoning_tokens', 0),
            ),
            stopReason: $stop,
            model: (string) ($final['model'] ?? $model),
            requestId: isset($final['id']) ? (string) $final['id'] : null,
            raw: ['provider' => self::PROVIDER, 'content' => $output],
        );
    }

    /** @return array<string, mixed> */
    public function payload(string $model, ChatRequest $request, Capabilities $caps): array
    {
        $payload = [
            'model' => $model,
            'instructions' => $request->system,
            'input' => $this->input($request->messages, $caps),
            'store' => false,
            'stream' => true,
            'max_output_tokens' => $request->maxOutputTokens,
        ];

        if ($request->tools !== [] && $caps->tools) {
            $payload['tools'] = array_map(fn ($tool) => [
                'type' => 'function',
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => $tool->parameters,
                'strict' => false,
            ], $request->tools);
        }
        if ($request->outputSchema !== null && $caps->structuredOutput) {
            $payload['text'] = ['format' => ['type' => 'json_schema', 'name' => $request->schemaName, 'schema' => $request->outputSchema, 'strict' => true]];
        }
        if ($caps->reasoning) {
            $reasoning = [];
            if ($caps->effort && $request->effort !== null) {
                $reasoning['effort'] = $request->effort === 'max' ? 'xhigh' : $request->effort;
            }
            if ($request->showReasoning) {
                $reasoning['summary'] = 'auto';
            }
            if ($reasoning !== []) {
                $payload['reasoning'] = $reasoning;
            }
            $payload['include'] = ['reasoning.encrypted_content'];
        }
        if ($request->cacheKey !== null) {
            $payload['prompt_cache_key'] = PromptCacheKey::fit($request->cacheKey);
        }

        return $payload;
    }

    /**
     * @param  list<ChatMessage>  $messages
     * @return list<array<string, mixed>>
     */
    private function input(array $messages, Capabilities $caps): array
    {
        $input = [];
        foreach ($messages as $message) {
            if ($message->role === 'user') {
                $content = [];
                if ($message->text !== '') {
                    $content[] = ['type' => 'input_text', 'text' => $message->text];
                }
                foreach ($message->images as $image) {
                    if (! $caps->vision) {
                        throw new LlmException('O modelo não aceita imagens (capacidade "Imagens" desligada).', retryable: false);
                    }
                    $content[] = ['type' => 'input_image', 'image_url' => $image['data_uri'], 'detail' => $image['detail'] ?? 'auto'];
                }
                $input[] = ['role' => 'user', 'content' => $content];
            } elseif ($message->role === 'assistant') {
                $raw = $message->rawFor(self::PROVIDER);
                if ($raw !== null) {
                    array_push($input, ...$raw);

                    continue;
                }
                if ($message->text !== '') {
                    $input[] = ['role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $message->text]]];
                }
                foreach ($message->toolCalls as $call) {
                    $input[] = ['type' => 'function_call', 'call_id' => $call->id, 'name' => $call->name, 'arguments' => json_encode((object) $call->arguments, JSON_UNESCAPED_UNICODE)];
                }
            } else {
                $input[] = ['type' => 'function_call_output', 'call_id' => (string) $message->toolCallId, 'output' => $message->text];
            }
        }

        return $input;
    }

    public function models(ProviderConnection $connection): array
    {
        $response = $this->sendWithRetry(fn () => $this->client($connection->apiKey(), (string) $connection->baseUrl())->get('/models'), 'OpenAI');

        $models = [];
        foreach ((array) $response->json('data', []) as $row) {
            $id = (string) ($row['id'] ?? '');
            if (! self::isChatModel($id)) {
                continue;
            }
            $models[] = new ModelInfo($id, $id, self::guessCapabilities($id));
        }
        usort($models, fn (ModelInfo $a, ModelInfo $b) => strcmp($a->id, $b->id));

        return $models;
    }

    /** A listagem da OpenAI inclui embeddings, áudio, imagem e moderação: ficam de fora. */
    private static function isChatModel(string $id): bool
    {
        if (preg_match('/embedding|whisper|tts|dall-e|image|audio|realtime|transcribe|moderation|search|davinci|babbage|codex-mini/i', $id) === 1) {
            return false;
        }

        return preg_match('/^(gpt-|o\d|chatgpt)/i', $id) === 1;
    }

    /**
     * A API de modelos da OpenAI não informa capacidades: estimativa pelo nome, ajustável no painel.
     *
     * @return array<string, bool>
     */
    private static function guessCapabilities(string $id): array
    {
        $reasoning = preg_match('/^(o\d|gpt-5|gpt-[6-9])/i', $id) === 1;

        return (new Capabilities(
            tools: true,
            vision: preg_match('/^(gpt-4o|gpt-4\.1|gpt-[5-9]|o[3-9]|chatgpt)/i', $id) === 1,
            structuredOutput: preg_match('/^(gpt-4o|gpt-4\.1|gpt-[5-9]|o[1-9])/i', $id) === 1,
            reasoning: $reasoning,
            effort: $reasoning,
        ))->toArray();
    }
}
