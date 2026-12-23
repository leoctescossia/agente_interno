<?php

namespace App\Domain\Llm\Providers;

use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Llm\EmbeddingResponse;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\LlmResponse;
use App\Domain\Llm\ModelCapabilities;
use App\Domain\Llm\PromptCacheKey;
use App\Domain\Llm\TranscriptionResponse;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OpenAI Responses API. Sempre com store=false (sem retenção do lado do provedor para reuso),
 * saída estruturada estrita quando há schema e parâmetros filtrados pelas capacidades do modelo.
 */
final class OpenAiProvider implements LlmProvider
{
    /**
     * Chave do .env (OPENAI_API_KEY); sem ela, a da conexão OpenAI cadastrada no painel pelo tenant
     * atual (a mesma usada pelos agentes). Vale para mídia e base de conhecimento.
     *
     * @return array{0: string, 1: string}
     *
     * @throws LlmException
     */
    public static function credentials(): array
    {
        $apiKey = config('ane.llm.openai.api_key');
        if (is_string($apiKey) && $apiKey !== '') {
            return [$apiKey, (string) config('ane.llm.openai.base_url')];
        }
        $tenants = app(TenantContext::class);
        $connection = $tenants->current() !== null
            ? ProviderConnection::query()->where('type', ProviderType::OpenAi)->whereNotNull('api_key')->orderBy('created_at')->get()
                ->first(fn (ProviderConnection $c) => is_string($c->api_key) && $c->api_key !== '')
            : null;
        if ($connection === null) {
            throw new LlmException('Sem chave da OpenAI: cadastre uma conexão OpenAI em Provedores e modelos ou defina OPENAI_API_KEY.', retryable: false);
        }

        return [(string) $connection->api_key, filled($connection->base_url) ? rtrim((string) $connection->base_url, '/') : (string) config('ane.llm.openai.base_url')];
    }

    public function generate(LlmRequest $request, string $model): LlmResponse
    {
        [$apiKey, $baseUrl] = self::credentials();

        $payload = $this->payload($request, $model, ModelCapabilities::for($model));
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                $response = Http::withToken($apiKey)
                    ->baseUrl($baseUrl)
                    ->timeout((int) config('ane.llm.openai.timeout_s'))
                    ->connectTimeout((int) config('ane.llm.openai.connect_timeout_s'))
                    ->acceptJson()
                    ->post('/responses', $payload);
            } catch (ConnectionException $e) {
                if ($attempt <= (int) config('ane.llm.openai.max_retries')) {
                    usleep($this->backoffMs($attempt, null) * 1000);

                    continue;
                }
                throw new LlmException('Falha de conexão com o provedor: '.$e->getMessage());
            }

            if ($response->successful()) {
                return $this->parse($response, $request, $model);
            }

            $status = $response->status();
            $retryable = $status === 429 || $status >= 500;
            if ($retryable && $attempt <= (int) config('ane.llm.openai.max_retries')) {
                usleep($this->backoffMs($attempt, $response->header('Retry-After')) * 1000);

                continue;
            }

            $message = (string) ($response->json('error.message') ?? 'erro HTTP '.$status);
            throw new LlmException("Provedor respondeu $status: $message", $retryable, $status);
        }
    }

    public function embed(array $texts, string $model, int $dimensions): EmbeddingResponse
    {
        [$apiKey, $baseUrl] = self::credentials();

        try {
            $response = Http::withToken($apiKey)
                ->baseUrl($baseUrl)
                ->timeout((int) config('ane.llm.openai.timeout_s'))
                ->connectTimeout((int) config('ane.llm.openai.connect_timeout_s'))
                ->retry((int) config('ane.llm.openai.max_retries') + 1, 500, fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())), throw: false)
                ->acceptJson()
                ->post('/embeddings', ['model' => $model, 'input' => $texts, 'dimensions' => $dimensions, 'encoding_format' => 'float']);
        } catch (ConnectionException $e) {
            throw new LlmException('Falha de conexão com o provedor: '.$e->getMessage());
        }

        if (! $response->successful()) {
            $status = $response->status();
            throw new LlmException("Provedor respondeu $status: ".($response->json('error.message') ?? ''), $status === 429 || $status >= 500, $status);
        }

        $data = (array) $response->json('data', []);
        usort($data, fn ($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
        $vectors = array_map(fn ($row) => array_values(array_map('floatval', (array) ($row['embedding'] ?? []))), $data);
        if (count($vectors) !== count($texts) || ($vectors !== [] && count($vectors[0]) !== $dimensions)) {
            throw new LlmException('Resposta de embeddings inconsistente (quantidade ou dimensão).', retryable: false, invalidOutput: true);
        }

        return new EmbeddingResponse($vectors, (string) ($response->json('model') ?? $model), (int) $response->json('usage.prompt_tokens', 0));
    }

    public function transcribe(string $audio, string $filename, string $model, ?ProviderConnection $connection = null): TranscriptionResponse
    {
        [$apiKey, $baseUrl] = $connection !== null ? [(string) $connection->apiKey(), (string) $connection->baseUrl()] : self::credentials();
        // `languages` é do gpt-transcribe; Whisper e serviços compatíveis usam `language`.
        $languages = (array) config('ane.media.audio.languages');
        $language = str_starts_with($model, 'gpt-transcribe') ? ['languages' => $languages] : ['language' => $languages[0] ?? 'pt'];

        try {
            $response = Http::baseUrl($baseUrl)
                // Serviço local (ex.: Whisper num servidor próprio) pode não ter chave.
                ->when($apiKey !== '', fn (PendingRequest $http) => $http->withToken($apiKey))
                ->timeout((int) config('ane.llm.openai.timeout_s'))
                ->connectTimeout((int) config('ane.llm.openai.connect_timeout_s'))
                ->retry((int) config('ane.llm.openai.max_retries') + 1, 500, fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())), throw: false)
                ->acceptJson()
                ->attach('file', $audio, $filename)
                ->post('/audio/transcriptions', ['model' => $model, ...$language]);
        } catch (ConnectionException $e) {
            throw new LlmException('Falha de conexão com o provedor: '.$e->getMessage());
        }

        if (! $response->successful()) {
            $status = $response->status();
            throw new LlmException("Provedor respondeu $status: ".($response->json('error.message') ?? ''), $status === 429 || $status >= 500, $status);
        }
        $seconds = $response->json('usage.seconds');

        return new TranscriptionResponse(trim((string) $response->json('text')), $model, is_numeric($seconds) ? (float) $seconds : null);
    }

    /** @return array<string, mixed> */
    public function payload(LlmRequest $request, string $model, ModelCapabilities $caps): array
    {
        $input = [];
        $lastUser = null;
        foreach ($request->messages as $i => $message) {
            $input[] = [
                'role' => $message['role'] === 'system' ? 'developer' : $message['role'],
                'content' => [['type' => $message['role'] === 'assistant' ? 'output_text' : 'input_text', 'text' => $message['text']]],
            ];
            if ($message['role'] === 'user') {
                $lastUser = $i;
            }
        }

        if ($request->images !== []) {
            if (! $caps->vision) {
                throw new LlmException("O modelo $model não aceita imagens (capacidade vision desligada).", retryable: false);
            }
            if ($lastUser === null) {
                $input[] = ['role' => 'user', 'content' => []];
                $lastUser = array_key_last($input);
            }
            foreach ($request->images as $image) {
                $input[$lastUser]['content'][] = ['type' => 'input_image', 'image_url' => $image['data_uri'], 'detail' => $image['detail']];
            }
        }

        $payload = ['model' => $model, 'input' => $input, 'store' => false];

        $slot = (array) config('ane.llm.slots.'.$request->slot, []);
        $payload['max_output_tokens'] = $request->maxOutputTokens ?? ($slot['max_output_tokens'] ?? 1000);

        if ($request->schema !== null) {
            if (! $caps->structuredOutput) {
                throw new LlmException("O modelo $model não suporta saída estruturada.", retryable: false);
            }
            $payload['text'] = ['format' => ['type' => 'json_schema', 'name' => $request->schemaName ?? 'saida', 'schema' => $request->schema, 'strict' => true]];
        }

        $dropped = [];
        if (isset($slot['reasoning_effort'])) {
            $caps->reasoningEffort ? $payload['reasoning'] = ['effort' => $slot['reasoning_effort']] : $dropped[] = 'reasoning_effort';
        }
        if ($request->cacheKey !== null) {
            $caps->promptCacheKey ? $payload['prompt_cache_key'] = PromptCacheKey::fit($request->cacheKey) : $dropped[] = 'prompt_cache_key';
        }
        if ($dropped !== []) {
            Log::debug('llm.parametros_removidos', ['modelo' => $model, 'parametros' => $dropped]);
        }

        return $payload;
    }

    private function parse(Response $response, LlmRequest $request, string $model): LlmResponse
    {
        $data = (array) $response->json();

        if (($data['status'] ?? 'completed') === 'incomplete') {
            throw new LlmException('Resposta incompleta: '.($data['incomplete_details']['reason'] ?? 'desconhecido'));
        }

        $text = '';
        foreach ($data['output'] ?? [] as $item) {
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'output_text') {
                    $text .= $part['text'];
                } elseif (($part['type'] ?? null) === 'refusal') {
                    throw new LlmException('O modelo recusou: '.($part['refusal'] ?? ''), retryable: false);
                }
            }
        }

        $json = null;
        if ($request->schema !== null) {
            $json = json_decode($text, true);
            if (! is_array($json)) {
                throw new LlmException('Saída estruturada não é JSON válido.', invalidOutput: true);
            }
        }

        $usage = $data['usage'] ?? [];

        return new LlmResponse(
            $text,
            $json,
            (string) ($data['model'] ?? $model),
            (int) ($usage['input_tokens'] ?? 0),
            (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0),
            (int) ($usage['output_tokens'] ?? 0),
            (int) ($usage['output_tokens_details']['reasoning_tokens'] ?? 0),
            isset($data['id']) ? (string) $data['id'] : null,
        );
    }

    private function backoffMs(int $attempt, ?string $retryAfter): int
    {
        if ($retryAfter !== null && is_numeric($retryAfter)) {
            return (int) min(10_000, (float) $retryAfter * 1000);
        }

        return min(8_000, 500 * (2 ** ($attempt - 1)));
    }
}
