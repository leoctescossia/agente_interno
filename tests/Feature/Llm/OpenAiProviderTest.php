<?php

use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\PromptCacheKey;
use App\Domain\Llm\Providers\OpenAiProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['ane.llm.openai.api_key' => 'sk-teste', 'ane.llm.openai.max_retries' => 1]);
    $this->request = new LlmRequest('interpreter', 'interpretacao', [
        ['role' => 'system', 'text' => 'regras'],
        ['role' => 'user', 'text' => 'dados'],
    ], ['type' => 'object', 'additionalProperties' => false, 'required' => ['ok'], 'properties' => ['ok' => ['type' => 'boolean']]], 'teste', [], 'cache-1');
    $this->ok = fn (string $text = '{"ok":true}') => Http::response([
        'id' => 'resp_1', 'model' => 'gpt-6.1-terra-2026', 'status' => 'completed',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]],
        'usage' => ['input_tokens' => 1200, 'input_tokens_details' => ['cached_tokens' => 1000], 'output_tokens' => 50, 'output_tokens_details' => ['reasoning_tokens' => 20]],
    ]);
});

it('monta o pedido na Responses API com schema estrito, store=false e cache de prompt', function () {
    Http::fake(['api.openai.com/*' => ($this->ok)()]);

    $response = (new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra');

    Http::assertSent(function (Request $r) {
        $body = $r->data();

        return $r->url() === 'https://api.openai.com/v1/responses'
            && $r->hasHeader('Authorization', 'Bearer sk-teste')
            && $body['model'] === 'gpt-6.1-terra'
            && $body['store'] === false
            && $body['input'][0]['role'] === 'developer'
            && $body['input'][1]['content'][0] === ['type' => 'input_text', 'text' => 'dados']
            && $body['text']['format']['type'] === 'json_schema'
            && $body['text']['format']['strict'] === true
            && $body['reasoning'] === ['effort' => 'low']
            && $body['prompt_cache_key'] === 'cache-1'
            && $body['max_output_tokens'] === 1200;
    });

    expect($response->json)->toBe(['ok' => true])
        ->and($response->model)->toBe('gpt-6.1-terra-2026')
        ->and([$response->inputTokens, $response->cachedTokens, $response->outputTokens, $response->reasoningTokens])->toBe([1200, 1000, 50, 20])
        ->and($response->providerRequestId)->toBe('resp_1');
});

it('remove parâmetros que o modelo não aceita (mapa de capacidades)', function () {
    config(['ane.llm.models.modelo-simples' => ['structured_output' => true, 'vision' => false, 'reasoning_effort' => false, 'temperature' => true, 'prompt_cache_key' => false]]);
    Http::fake(['api.openai.com/*' => ($this->ok)()]);

    (new OpenAiProvider)->generate($this->request, 'modelo-simples');

    Http::assertSent(fn (Request $r) => ! isset($r->data()['reasoning']) && ! isset($r->data()['prompt_cache_key']));
    expect(fn () => (new OpenAiProvider)->generate(new LlmRequest('media', 'x', [['role' => 'user', 'text' => 'a']], images: [['data_uri' => 'data:image/png;base64,AA', 'detail' => 'low']]), 'modelo-simples'))
        ->toThrow(LlmException::class, 'não aceita imagens');
});

it('envia imagens na última mensagem do usuário com o nível de detalhe', function () {
    Http::fake(['api.openai.com/*' => ($this->ok)()]);

    (new OpenAiProvider)->generate(new LlmRequest('media', 'classificacao', [['role' => 'user', 'text' => 'classifique']], images: [['data_uri' => 'data:image/jpeg;base64,AAA', 'detail' => 'low']]), 'gpt-6.1-terra');

    Http::assertSent(fn (Request $r) => $r->data()['input'][0]['content'][1] === ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,AAA', 'detail' => 'low']);
});

it('repete em 429 respeitando Retry-After e desiste em erro de cliente', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(['error' => ['message' => 'rate']], 429, ['Retry-After' => '0'])
        ->pushResponse(($this->ok)())
        ->push(['error' => ['message' => 'schema inválido']], 400)]);
    expect((new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra')->json)->toBe(['ok' => true]);

    try {
        (new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra');
        $this->fail('deveria falhar');
    } catch (LlmException $e) {
        expect($e->retryable)->toBeFalse()->and($e->getMessage())->toContain('schema inválido');
    }
});

it('trata JSON inválido, recusa, resposta incompleta e chave ausente', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->pushResponse(($this->ok)('não é json'))
        ->push(['status' => 'completed', 'output' => [['content' => [['type' => 'refusal', 'refusal' => 'não posso']]]]])
        ->push(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']])]);

    expect(fn () => (new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra'))->toThrow(fn (LlmException $e) => expect($e->invalidOutput)->toBeTrue());
    expect(fn () => (new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra'))->toThrow(LlmException::class, 'recusou');
    expect(fn () => (new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra'))->toThrow(LlmException::class, 'max_output_tokens');

    config(['ane.llm.openai.api_key' => null]);
    expect(fn () => (new OpenAiProvider)->generate($this->request, 'gpt-6.1-terra'))->toThrow(LlmException::class, 'OPENAI_API_KEY');
});

it('gera embeddings em lote na ordem dos textos e confere a dimensão', function () {
    Http::fake(['api.openai.com/v1/embeddings' => Http::response([
        'model' => 'text-embedding-3-small',
        'data' => [['index' => 1, 'embedding' => [0.0, 1.0]], ['index' => 0, 'embedding' => [1.0, 0.0]]],
        'usage' => ['prompt_tokens' => 12],
    ])]);

    $response = (new OpenAiProvider)->embed(['a', 'b'], 'text-embedding-3-small', 2);

    Http::assertSent(fn (Request $r) => $r->data() === ['model' => 'text-embedding-3-small', 'input' => ['a', 'b'], 'dimensions' => 2, 'encoding_format' => 'float']);
    expect($response->vectors)->toBe([[1.0, 0.0], [0.0, 1.0]])->and($response->inputTokens)->toBe(12);

    expect(fn () => (new OpenAiProvider)->embed(['a', 'b'], 'text-embedding-3-small', 3))->toThrow(LlmException::class, 'dimensão');
});

it('chave de cache maior que 64 caracteres vai encurtada e estável (a OpenAI recusa com 400)', function () {
    $long = 'midia.classificacao:01a28a72-5ce7-7cb0-b13e-a3e76c056674:0123456789abcdef';
    expect(strlen($long))->toBeGreaterThan(64)
        ->and(strlen(PromptCacheKey::fit($long)))->toBe(64)
        ->and(PromptCacheKey::fit($long))->toBe(PromptCacheKey::fit($long))
        ->and(PromptCacheKey::fit($long))->toStartWith('midia.classificacao:')
        ->and(PromptCacheKey::fit($long))->not->toBe(PromptCacheKey::fit($long.'x'))
        ->and(PromptCacheKey::fit('curta'))->toBe('curta');

    Http::fake(['api.openai.com/*' => ($this->ok)()]);
    $request = new LlmRequest('interpreter', 'interpretacao', [['role' => 'user', 'text' => 'dados']],
        ['type' => 'object', 'additionalProperties' => false, 'required' => ['ok'], 'properties' => ['ok' => ['type' => 'boolean']]], 'teste', [], $long);
    (new OpenAiProvider)->generate($request, 'gpt-6.1-terra');
    Http::assertSent(fn (Request $r) => strlen($r->data()['prompt_cache_key']) === 64);
});
