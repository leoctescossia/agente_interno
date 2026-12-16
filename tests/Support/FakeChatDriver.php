<?php

namespace Tests\Support;

use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Contracts\ChatDriver;
use App\Domain\Ai\Providers\ModelInfo;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Llm\LlmException;
use Closure;

/** Driver falso: respostas em fila (resultado ou exceção) e registro dos pedidos. */
class FakeChatDriver implements ChatDriver
{
    /** @var list<ChatResult|LlmException|Closure(ChatRequest): ChatResult> */
    public array $queue = [];

    /** @var list<array{model: string, request: ChatRequest, caps: Capabilities}> */
    public array $requests = [];

    /** @var list<ModelInfo> */
    public array $catalog = [];

    public function push(ChatResult|LlmException|Closure $response): self
    {
        $this->queue[] = $response;

        return $this;
    }

    public static function text(string $text, string $reasoning = '', int $input = 100, int $output = 20, array $toolCalls = []): ChatResult
    {
        return new ChatResult($text, $reasoning, $toolCalls, new ChatUsage(input: $input, output: $output),
            $toolCalls !== [] ? ChatResult::STOP_TOOL_USE : ChatResult::STOP_END, 'fake-model', 'req-'.count($toolCalls));
    }

    public function chat(ProviderConnection $connection, string $model, ChatRequest $request, Capabilities $caps, ?Closure $onEvent = null): ChatResult
    {
        $this->requests[] = ['model' => $model, 'request' => $request, 'caps' => $caps];
        $next = array_shift($this->queue) ?? self::text('ok');
        if ($next instanceof LlmException) {
            throw $next;
        }
        $result = $next instanceof Closure ? $next($request) : $next;
        if ($onEvent !== null) {
            if ($result->reasoning !== '') {
                $onEvent(new ChatEvent(ChatEvent::REASONING, $result->reasoning));
            }
            if ($result->text !== '') {
                $onEvent(new ChatEvent(ChatEvent::TEXT, $result->text));
            }
            foreach ($result->toolCalls as $call) {
                $onEvent(new ChatEvent(ChatEvent::TOOL_CALL, toolCall: $call));
            }
        }

        return $result;
    }

    public function models(ProviderConnection $connection): array
    {
        return $this->catalog;
    }
}
