<?php

namespace App\Domain\Ai\Providers\Drivers;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use Anthropic\Messages\Message;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\TextBlock;
use Anthropic\Messages\TextDelta;
use Anthropic\Messages\ThinkingBlock;
use Anthropic\Messages\ThinkingDelta;
use Anthropic\Messages\ToolUseBlock;
use Anthropic\Models\ModelInfo as AnthropicModelInfo;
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
use Closure;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;

/**
 * Anthropic pelo SDK oficial em PHP. Raciocínio adaptativo com resumo visível (quando o agente
 * mostra o raciocínio), esforço por agente, saída estruturada e cache do prompt de sistema.
 * Os blocos de raciocínio voltam intactos no laço de ferramentas (`raw`).
 */
final class AnthropicDriver implements ChatDriver
{
    public const PROVIDER = 'anthropic';

    /**
     * Preços públicos por milhão de tokens (micro-USD) dos modelos atuais, para pré-preencher o
     * catálogo. A API de modelos não informa preço; o painel permite corrigir.
     * Escrita no cache = 1,25 × entrada (cache de 5 minutos).
     *
     * @var array<string, array{input: int, cached_input: int|null, output: int}>
     */
    private const KNOWN_PRICES = [
        'claude-fable-5-2' => ['input' => 8_000_000, 'cached_input' => 200_000, 'output' => 40_000_000],
        'claude-opus-5-5' => ['input' => 4_000_000, 'cached_input' => 200_000, 'output' => 20_000_000],
        'claude-sonnet-5-5' => ['input' => 2_000_000, 'cached_input' => 100_000, 'output' => 10_000_000],
        'claude-haiku-5-5' => ['input' => 100_000, 'cached_input' => null, 'output' => 500_000],
    ];

    /** @param ClientInterface|null $transport cliente HTTP (testes injetam um falso) */
    public function __construct(private readonly ?ClientInterface $transport = null) {}

    public function chat(ProviderConnection $connection, string $model, ChatRequest $request, Capabilities $caps, ?Closure $onEvent = null): ChatResult
    {
        $client = $this->client($connection, stream: true);
        $params = $this->params($model, $request, $caps);

        try {
            $stream = $client->messages->createStream(...$params);
            $accumulator = MessageAccumulator::forMessages();
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
                if ($onEvent !== null && $event instanceof RawContentBlockDeltaEvent) {
                    if ($event->delta instanceof TextDelta) {
                        $onEvent(new ChatEvent(ChatEvent::TEXT, $event->delta->text));
                    } elseif ($event->delta instanceof ThinkingDelta) {
                        $onEvent(new ChatEvent(ChatEvent::REASONING, $event->delta->thinking));
                    }
                }
            }
            $message = $accumulator->message();
            if (! $message instanceof Message) {
                throw new LlmException('Anthropic: resposta em formato inesperado.', retryable: false);
            }
        } catch (APIStatusException $e) {
            $status = $e->status;
            throw new LlmException('Anthropic respondeu '.($status ?? '?').': '.($e->getAPIMessage() ?? $e->getMessage()), $status === null || $status === 429 || $status >= 500, $status);
        } catch (APIConnectionException $e) {
            throw new LlmException('Falha de conexão com a Anthropic: '.$e->getMessage());
        }

        $text = '';
        $reasoning = '';
        $toolCalls = [];
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            } elseif ($block instanceof ThinkingBlock) {
                $reasoning .= ($reasoning !== '' ? "\n\n" : '').$block->thinking;
            } elseif ($block instanceof ToolUseBlock) {
                /** @var array<string, mixed> $input */
                $input = (array) $block->input;
                $call = new ToolCall($block->id, $block->name, $input);
                $toolCalls[] = $call;
                $onEvent?->__invoke(new ChatEvent(ChatEvent::TOOL_CALL, toolCall: $call));
            }
        }

        $stopReason = $message->stopReason ?? 'end_turn';
        $usage = $message->usage;
        $cacheRead = (int) $usage->cacheReadInputTokens;
        $cacheWrite = (int) $usage->cacheCreationInputTokens;

        return new ChatResult(
            text: $text,
            reasoning: trim($reasoning),
            toolCalls: $toolCalls,
            usage: new ChatUsage(
                input: $usage->inputTokens + $cacheRead + $cacheWrite,
                cachedRead: $cacheRead,
                cacheWrite: $cacheWrite,
                output: $usage->outputTokens,
            ),
            stopReason: match ($stopReason) {
                'tool_use' => ChatResult::STOP_TOOL_USE,
                'max_tokens' => ChatResult::STOP_MAX_TOKENS,
                'refusal' => ChatResult::STOP_REFUSAL,
                default => ChatResult::STOP_END,
            },
            model: $message->model,
            requestId: $message->id,
            raw: ['provider' => self::PROVIDER, 'content' => $message->content],
        );
    }

    /** @return array<string, mixed> argumentos nomeados de messages->createStream() */
    public function params(string $model, ChatRequest $request, Capabilities $caps): array
    {
        $params = [
            'model' => $model,
            'maxTokens' => $request->maxOutputTokens,
            'system' => [['type' => 'text', 'text' => $request->system, 'cacheControl' => ['type' => 'ephemeral']]],
            'messages' => $this->messages($request->messages, $caps),
        ];

        if ($request->tools !== [] && $caps->tools) {
            $params['tools'] = array_map(fn ($tool) => [
                'name' => $tool->name,
                'description' => $tool->description,
                'inputSchema' => $tool->parameters,
            ], $request->tools);
        }
        if ($caps->reasoning) {
            $params['thinking'] = ['type' => 'adaptive', 'display' => $request->showReasoning ? 'summarized' : 'omitted'];
        }

        $output = [];
        if ($caps->effort && $request->effort !== null) {
            $output['effort'] = $request->effort;
        }
        if ($request->outputSchema !== null && $caps->structuredOutput) {
            $output['format'] = ['type' => 'json_schema', 'schema' => $request->outputSchema];
        }
        if ($output !== []) {
            $params['outputConfig'] = $output;
        }

        return $params;
    }

    /**
     * Resultados de ferramenta consecutivos viram uma única mensagem de usuário (exigência da API).
     *
     * @param  list<ChatMessage>  $messages
     * @return list<array{role: string, content: mixed}>
     */
    private function messages(array $messages, Capabilities $caps): array
    {
        $out = [];
        foreach ($messages as $message) {
            if ($message->role === 'tool') {
                $block = ['type' => 'tool_result', 'toolUseID' => (string) $message->toolCallId, 'content' => $message->text, 'isError' => $message->isError];
                $last = array_key_last($out);
                if ($last !== null && $out[$last]['role'] === 'user' && ($out[$last]['content'][0]['type'] ?? null) === 'tool_result') {
                    $out[$last]['content'][] = $block;
                } else {
                    $out[] = ['role' => 'user', 'content' => [$block]];
                }

                continue;
            }

            if ($message->role === 'assistant') {
                $raw = $message->rawFor(self::PROVIDER);
                if ($raw !== null) {
                    $out[] = ['role' => 'assistant', 'content' => $raw];

                    continue;
                }
                $content = [];
                if ($message->text !== '') {
                    $content[] = ['type' => 'text', 'text' => $message->text];
                }
                foreach ($message->toolCalls as $call) {
                    $content[] = ['type' => 'tool_use', 'id' => $call->id, 'name' => $call->name, 'input' => (object) $call->arguments];
                }
                $out[] = ['role' => 'assistant', 'content' => $content];

                continue;
            }

            $content = [];
            foreach ($message->images as $image) {
                if (! $caps->vision) {
                    throw new LlmException('O modelo não aceita imagens (capacidade "Imagens" desligada).', retryable: false);
                }
                [$type, $data] = DataUri::split($image['data_uri']);
                $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $type, 'data' => $data]];
            }
            $content[] = ['type' => 'text', 'text' => $message->text !== '' ? $message->text : '(sem texto)'];
            $out[] = ['role' => 'user', 'content' => $content];
        }

        return $out;
    }

    public function models(ProviderConnection $connection): array
    {
        try {
            $page = $this->client($connection)->models->list(limit: 100);
            $models = [];
            foreach ($page->pagingEachItem() as $info) {
                $models[] = $this->modelInfo($info);
            }
        } catch (APIStatusException $e) {
            throw new LlmException('Anthropic respondeu '.($e->status ?? '?').': '.($e->getAPIMessage() ?? $e->getMessage()), false, $e->status);
        } catch (APIConnectionException $e) {
            throw new LlmException('Falha de conexão com a Anthropic: '.$e->getMessage());
        }

        return $models;
    }

    private function modelInfo(AnthropicModelInfo $info): ModelInfo
    {
        $c = $info->capabilities;
        $price = self::KNOWN_PRICES[$info->id] ?? null;

        return new ModelInfo(
            id: $info->id,
            label: $info->displayName,
            capabilities: (new Capabilities(
                tools: true,
                vision: $c === null || $c->imageInput->supported,
                structuredOutput: $c !== null && $c->structuredOutputs->supported,
                reasoning: $c !== null && $c->thinking->supported && $c->thinking->types->adaptive->supported,
                effort: $c !== null && $c->effort->supported,
            ))->toArray(),
            contextWindow: $info->maxInputTokens,
            maxOutputTokens: $info->maxTokens,
            prices: $price === null ? [] : array_filter([
                'input' => $price['input'],
                'cached_input' => $price['cached_input'],
                'cache_write' => (int) round($price['input'] * 1.25),
                'output' => $price['output'],
            ], fn ($v) => $v !== null),
        );
    }

    private function client(ProviderConnection $connection, bool $stream = false): Client
    {
        $timeout = (int) config('ane.ai.timeout_s', 300);
        $options = ['maxRetries' => (int) config('ane.ai.max_retries', 2)];
        if ($this->transport !== null) {
            $options['transporter'] = $this->transport;
            $options['streamingTransporter'] = $this->transport;
        } else {
            $options['transporter'] = new GuzzleClient(['timeout' => 60, 'connect_timeout' => (int) config('ane.ai.connect_timeout_s', 10)]);
            if ($stream) {
                $options['streamingTransporter'] = new GuzzleClient([
                    'timeout' => $timeout,
                    'connect_timeout' => (int) config('ane.ai.connect_timeout_s', 10),
                    'read_timeout' => (int) config('ane.ai.read_timeout_s', 120),
                    'stream' => true,
                ]);
            }
        }

        $baseUrl = $connection->baseUrl();

        return new Client(apiKey: (string) $connection->api_key, baseUrl: $baseUrl, requestOptions: $options);
    }
}
