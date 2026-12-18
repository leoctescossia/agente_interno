<?php

use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatTool;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\Drivers\AnthropicDriver;
use App\Domain\Ai\Providers\Drivers\OpenAiCompatibleDriver;
use App\Domain\Ai\Providers\Drivers\OpenAiDriver;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function sse(array $events, bool $named = false): string
{
    $out = '';
    foreach ($events as $event) {
        if ($named) {
            $out .= 'event: '.$event['type']."\n";
        }
        $out .= 'data: '.json_encode($event)."\n\n";
    }

    return $out;
}

function connection(ProviderType $type, ?string $baseUrl = null): ProviderConnection
{
    return new ProviderConnection(['name' => 'x', 'type' => $type, 'api_key' => 'sk-test', 'base_url' => $baseUrl]);
}

function toolRequest(): ChatRequest
{
    return new ChatRequest(
        system: 'Você é um agente.',
        messages: [
            ChatMessage::user('Qual o saldo?'),
            ChatMessage::assistant('', [new ToolCall('call_0', 'saldo', ['conta' => '1'])]),
            ChatMessage::toolResult('call_0', '{"saldo": 10}'),
        ],
        tools: [new ChatTool('saldo', 'Consulta o saldo', ['type' => 'object', 'properties' => ['conta' => ['type' => 'string']], 'required' => ['conta']])],
        outputSchema: ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x'], 'additionalProperties' => false],
        effort: 'max',
    );
}

it('OpenAI: transmite texto e resumo de raciocínio, junta ferramentas e uso, e devolve o estado cifrado', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::response(sse([
        ['type' => 'response.reasoning_summary_text.delta', 'delta' => 'Vou consultar'],
        ['type' => 'response.output_text.delta', 'delta' => 'Um '],
        ['type' => 'response.output_text.delta', 'delta' => 'momento'],
        ['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'call_id' => 'c1', 'name' => 'saldo', 'arguments' => '{"conta":"9"}']],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'model' => 'gpt-6', 'status' => 'completed',
            'output' => [['type' => 'reasoning', 'encrypted_content' => 'xyz'], ['type' => 'function_call', 'call_id' => 'c1']],
            'usage' => ['input_tokens' => 120, 'input_tokens_details' => ['cached_tokens' => 100], 'output_tokens' => 30, 'output_tokens_details' => ['reasoning_tokens' => 12]]]],
    ]))]);

    $events = [];
    $caps = new Capabilities(tools: true, vision: true, structuredOutput: true, reasoning: true, effort: true);
    $result = (new OpenAiDriver)->chat(connection(ProviderType::OpenAi), 'gpt-6', toolRequest(), $caps, function (ChatEvent $e) use (&$events) {
        $events[] = $e->type.':'.($e->toolCall->name ?? $e->delta);
    });

    expect($result->text)->toBe('Um momento')
        ->and($result->reasoning)->toBe('Vou consultar')
        ->and($result->toolCalls[0]->arguments)->toBe(['conta' => '9'])
        ->and($result->stopReason)->toBe(ChatResult::STOP_TOOL_USE)
        ->and($result->usage->input)->toBe(120)->and($result->usage->cachedRead)->toBe(100)->and($result->usage->reasoning)->toBe(12)
        ->and($result->raw['content'][0]['encrypted_content'])->toBe('xyz')
        ->and($events)->toBe(['reasoning:Vou consultar', 'text:Um ', 'text:momento', 'tool_call:saldo']);

    Http::assertSent(function (Request $r) {
        $body = $r->data();

        return $body['store'] === false && $body['stream'] === true
            && $body['reasoning'] === ['effort' => 'xhigh', 'summary' => 'auto']
            && $body['text']['format']['strict'] === true
            && $body['input'][1] === ['type' => 'function_call', 'call_id' => 'call_0', 'name' => 'saldo', 'arguments' => '{"conta":"1"}']
            && $body['input'][2] === ['type' => 'function_call_output', 'call_id' => 'call_0', 'output' => '{"saldo": 10}']
            && $r->header('Authorization')[0] === 'Bearer sk-test';
    });
});

it('OpenAI: não envia recursos que o modelo não suporta e devolve o raw intacto no laço', function () {
    $caps = new Capabilities(tools: true);
    $raw = ['provider' => 'openai', 'content' => [['type' => 'reasoning', 'encrypted_content' => 'abc']]];
    $request = new ChatRequest('s', [ChatMessage::user('oi'), ChatMessage::assistant('x', [], $raw)], outputSchema: ['type' => 'object'], effort: 'low');

    $payload = (new OpenAiDriver)->payload('gpt-4o', $request, $caps);

    expect($payload)->not->toHaveKeys(['reasoning', 'text', 'include'])
        ->and($payload['input'][1])->toBe(['type' => 'reasoning', 'encrypted_content' => 'abc']);
    expect(fn () => (new OpenAiDriver)->payload('m', new ChatRequest('s', [ChatMessage::user('a', [['data_uri' => 'data:image/png;base64,AA==']])]), $caps))
        ->toThrow(LlmException::class, 'não aceita imagens');
});

it('OpenAI: 401 vira erro não recuperável; 5xx é tentado de novo', function () {
    config(['ane.ai.max_retries' => 1]);
    Http::fake(['*' => Http::sequence()->push(['error' => ['message' => 'boom']], 500)->push(['error' => ['message' => 'Incorrect API key']], 401)]);

    expect(fn () => (new OpenAiDriver)->chat(connection(ProviderType::OpenAi), 'gpt-6', new ChatRequest('s', [ChatMessage::user('oi')]), new Capabilities))
        ->toThrow(fn (LlmException $e) => expect($e->httpStatus)->toBe(401)->and($e->retryable)->toBeFalse()->and($e->getMessage())->toContain('Incorrect API key'));
    Http::assertSentCount(2);
});

it('OpenRouter: acumula chamadas de ferramenta em pedaços, raciocínio, reasoning_details e custo informado', function () {
    Http::fake(['openrouter.ai/api/v1/chat/completions' => Http::response(sse([
        ['id' => 'gen-1', 'model' => 'google/gemini', 'choices' => [['delta' => ['reasoning' => 'Analisando', 'reasoning_details' => [['type' => 'reasoning.text', 'text' => 'Analisando']]]]]],
        ['id' => 'gen-1', 'choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'tc1', 'function' => ['name' => 'saldo', 'arguments' => '{"con']]]]]]],
        ['id' => 'gen-1', 'choices' => [['delta' => ['tool_calls' => [['index' => 0, 'function' => ['arguments' => 'ta":"2"}']]]], 'finish_reason' => 'tool_calls']]],
        ['id' => 'gen-1', 'choices' => [], 'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10, 'cost' => 0.00042, 'prompt_tokens_details' => ['cached_tokens' => 20]]],
    ])."data: [DONE]\n\n")]);

    $caps = new Capabilities(tools: true, structuredOutput: true, reasoning: true, effort: true);
    $result = (new OpenAiCompatibleDriver)->chat(connection(ProviderType::OpenRouter), 'google/gemini', toolRequest(), $caps);

    expect($result->toolCalls)->toHaveCount(1)
        ->and($result->toolCalls[0]->id)->toBe('tc1')
        ->and($result->toolCalls[0]->arguments)->toBe(['conta' => '2'])
        ->and($result->reasoning)->toBe('Analisando')
        ->and($result->raw)->toBe(['provider' => 'openrouter', 'content' => [['type' => 'reasoning.text', 'text' => 'Analisando']]])
        ->and($result->costMicros)->toBe(420)
        ->and($result->usage->cachedRead)->toBe(20);

    Http::assertSent(function (Request $r) {
        $body = $r->data();

        return $body['reasoning'] === ['exclude' => false, 'effort' => 'high']
            && $body['messages'][0] === ['role' => 'system', 'content' => 'Você é um agente.']
            && $body['messages'][2]['tool_calls'][0]['function']['arguments'] === '{"conta":"1"}'
            && $body['messages'][3] === ['role' => 'tool', 'tool_call_id' => 'call_0', 'content' => '{"saldo": 10}']
            && $body['response_format']['type'] === 'json_schema'
            && $r->hasHeader('X-Title');
    });
});

it('compatível com OpenAI: funciona sem chave (servidor local) e lê reasoning_content', function () {
    Http::fake(['localhost:11434/v1/chat/completions' => Http::response(sse([
        ['choices' => [['delta' => ['reasoning_content' => 'hmm']]]],
        ['choices' => [['delta' => ['content' => 'Olá'], 'finish_reason' => 'stop']]],
    ]))]);

    $conn = new ProviderConnection(['name' => 'ollama', 'type' => ProviderType::OpenAiCompatible, 'base_url' => 'http://localhost:11434/v1']);
    $result = (new OpenAiCompatibleDriver)->chat($conn, 'llama', new ChatRequest('s', [ChatMessage::user('oi')], effort: 'low'), new Capabilities(reasoning: true, effort: true));

    expect($result->text)->toBe('Olá')->and($result->reasoning)->toBe('hmm')->and($result->stopReason)->toBe(ChatResult::STOP_END);
    Http::assertSent(fn (Request $r) => ! $r->hasHeader('Authorization') && $r->data()['reasoning_effort'] === 'low');
});

it('OpenRouter: catálogo com capacidades e preços convertidos', function () {
    Http::fake(['openrouter.ai/api/v1/models' => Http::response(['data' => [[
        'id' => 'google/gemini-x', 'name' => 'Gemini X', 'context_length' => 1000000,
        'supported_parameters' => ['tools', 'reasoning', 'structured_outputs'],
        'architecture' => ['input_modalities' => ['text', 'image']],
        'pricing' => ['prompt' => '0.00000125', 'completion' => '0.00001', 'input_cache_read' => '0.0000003'],
        'top_provider' => ['max_completion_tokens' => 65536],
    ]]])]);

    $models = (new OpenAiCompatibleDriver)->models(connection(ProviderType::OpenRouter));

    expect($models[0]->capabilities)->toBe(['tools' => true, 'vision' => true, 'structured_output' => true, 'reasoning' => true, 'effort' => true])
        ->and($models[0]->prices)->toBe(['input' => 1_250_000, 'cached_input' => 300_000, 'output' => 10_000_000])
        ->and($models[0]->contextWindow)->toBe(1000000)
        ->and($models[0]->maxOutputTokens)->toBe(65536);
});

it('Anthropic: streaming pelo SDK com raciocínio resumido, ferramenta, cache e parâmetros pelas capacidades', function () {
    $body = sse([
        ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 900, 'cache_creation_input_tokens' => 50, 'output_tokens' => 1]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Preciso do saldo']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Vou ver.']],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'content_block_start', 'index' => 2, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'saldo', 'input' => new stdClass]],
        ['type' => 'content_block_delta', 'index' => 2, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"conta": "3"}']],
        ['type' => 'content_block_stop', 'index' => 2],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use', 'stop_sequence' => null], 'usage' => ['output_tokens' => 42]],
        ['type' => 'message_stop'],
    ], named: true);

    $history = [];
    $stack = HandlerStack::create(new MockHandler([new PsrResponse(200, ['Content-Type' => 'text/event-stream'], $body)]));
    $stack->push(Middleware::history($history));
    $driver = new AnthropicDriver(new GuzzleClient(['handler' => $stack]));

    $events = [];
    $caps = new Capabilities(tools: true, structuredOutput: true, reasoning: true, effort: true);
    $result = $driver->chat(connection(ProviderType::Anthropic), 'claude-opus-5-5', toolRequest(), $caps, function (ChatEvent $e) use (&$events) {
        $events[] = $e->type;
    });

    expect($result->text)->toBe('Vou ver.')
        ->and($result->reasoning)->toBe('Preciso do saldo')
        ->and($result->toolCalls[0]->arguments)->toBe(['conta' => '3'])
        ->and($result->stopReason)->toBe(ChatResult::STOP_TOOL_USE)
        ->and($result->usage->input)->toBe(960)->and($result->usage->cachedRead)->toBe(900)->and($result->usage->cacheWrite)->toBe(50)
        ->and($result->usage->output)->toBe(42)
        ->and($result->raw['provider'])->toBe('anthropic')
        ->and($events)->toBe(['reasoning', 'text', 'tool_call']);

    $sent = json_decode((string) $history[0]['request']->getBody(), true);
    expect($sent['thinking'])->toBe(['type' => 'adaptive', 'display' => 'summarized'])
        ->and($sent['output_config']['effort'])->toBe('max')
        ->and($sent['output_config']['format']['type'])->toBe('json_schema')
        ->and($sent['system'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and($sent['messages'][1]['content'][0])->toMatchArray(['type' => 'tool_use', 'id' => 'call_0', 'name' => 'saldo'])
        ->and($sent['messages'][2]['content'][0])->toMatchArray(['type' => 'tool_result', 'tool_use_id' => 'call_0'])
        ->and($sent['tools'][0]['input_schema']['required'])->toBe(['conta'])
        ->and($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-test');

    // Sem raciocínio nem esforço no modelo: nada disso é enviado.
    $params = $driver->params('claude-x', new ChatRequest('s', [ChatMessage::user('oi')], effort: 'high'), new Capabilities);
    expect($params)->not->toHaveKeys(['thinking', 'outputConfig']);
});

it('Anthropic: erro da API vira LlmException com status', function () {
    $stack = HandlerStack::create(new MockHandler([new PsrResponse(401, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]))]));
    $driver = new AnthropicDriver(new GuzzleClient(['handler' => $stack]));

    expect(fn () => $driver->chat(connection(ProviderType::Anthropic), 'claude-opus-5-5', new ChatRequest('s', [ChatMessage::user('oi')]), new Capabilities))
        ->toThrow(fn (LlmException $e) => expect($e->httpStatus)->toBe(401)->and($e->retryable)->toBeFalse()->and($e->getMessage())->toContain('invalid x-api-key'));
});

it('OpenAI: chave de cache longa (mídia, rascunho) vai com no máximo 64 caracteres', function () {
    $key = 'agente:rascunho-01a28464-63b9-78e1-925c-1b11d371f24b:xxxxxxxxxxxxxxxx';
    $payload = (new OpenAiDriver)->payload('gpt-6', new ChatRequest('s', [ChatMessage::user('oi')], cacheKey: $key), new Capabilities(tools: true));

    expect(strlen($payload['prompt_cache_key']))->toBe(64)->and($payload['prompt_cache_key'])->toStartWith('agente:rascunho-');
});
