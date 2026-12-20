<?php

namespace Tests;

use App\Domain\Llm\Contracts\LlmProvider;
use App\Domain\Tenancy\ApiKeys;
use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeLlmProvider;
use Tests\Support\GuardsTestDatabase;

abstract class TestCase extends BaseTestCase
{
    use GuardsTestDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Redis real, bancos exclusivos de teste (14 = filas, 15 = cache/locks).
        Redis::connection('default')->flushdb();
        Redis::connection('cache')->flushdb();
        Storage::fake('media');

        // Por padrão os jobs são capturados; os testes executam os jobs explicitamente
        // para controlar o tempo (debounce) e a ordem.
        Queue::fake();

        // Nenhum teste fala com o provedor real (os evals com o modelo real ficam em tests/Evals).
        $this->llm = new FakeLlmProvider;
        $this->app->instance(LlmProvider::class, $this->llm);
    }

    protected FakeLlmProvider $llm;

    /**
     * @return array{tenant: Tenant, client: ApiClient, key: string, secret: string|null}
     */
    protected function makeClient(?string $callback = 'https://caller.test/ane', ?string $slug = null): array
    {
        $tenant = Tenant::create(['slug' => $slug ?? 't-'.Str::lower(Str::random(8)), 'name' => 'Tenant de teste']);
        $issued = app(ApiKeys::class)->issue($tenant, 'chamador', $callback);

        return ['tenant' => $tenant, 'client' => $issued['client'], 'key' => $issued['key'], 'secret' => $issued['callback_secret']];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function messagePayload(array $overrides = []): array
    {
        return array_merge([
            'message_id' => 'ext-'.Str::random(10),
            'conversation_key' => 'conta1:+5584999990000',
            'timestamp' => '2026-11-16T10:00:00-03:00',
            'text' => 'oi',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function postMessage(string $key, array $payload): TestResponse
    {
        return $this->withToken($key)->postJson('/api/v1/messages', $payload);
    }

    /** Executa código como o tenant (para consultas diretas nos testes). */
    protected function asTenant(Tenant $tenant, \Closure $callback): mixed
    {
        return app(TenantContext::class)->runAs($tenant, $callback);
    }
}
