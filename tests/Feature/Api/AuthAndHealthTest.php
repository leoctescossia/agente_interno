<?php

use App\Console\SchedulerHeartbeat;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Redis;

it('rejeita requisição sem chave com problem+json 401', function () {
    $response = $this->postJson('/api/v1/messages', $this->messagePayload());

    $response->assertStatus(401)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthorized')
        ->assertJsonStructure(['type', 'title', 'status', 'code', 'request_id']);
    expect($response->headers->get('X-Request-Id'))->toStartWith('req_');
});

it('rejeita chave malformada, inexistente ou com segredo errado', function (string $key) {
    $this->makeClient();

    $this->withToken($key)->getJson('/api/v1/conversations/conta1:x')->assertStatus(401);
})->with([
    'malformada' => 'abc',
    'prefixo inexistente' => 'ane_live_aaaaaaaaaaaa_'.str_repeat('A', 40),
]);

it('rejeita chave com segredo errado para um prefixo existente', function () {
    ['key' => $key] = $this->makeClient();
    $wrong = substr($key, 0, -1).(str_ends_with($key, 'A') ? 'B' : 'A');

    $this->withToken($wrong)->getJson('/api/v1/conversations/conta1:x')->assertStatus(401);
});

it('rejeita chave revogada e tenant inativo', function () {
    ['key' => $key, 'client' => $client, 'tenant' => $tenant] = $this->makeClient();
    $this->withToken($key)->getJson('/api/v1/conversations/conta1:x')->assertStatus(404);

    $this->asTenant($tenant, fn () => $client->forceFill(['revoked_at' => now()])->save());
    $this->withToken($key)->getJson('/api/v1/conversations/conta1:x')->assertStatus(401);

    ['key' => $key2, 'tenant' => $tenant2] = $this->makeClient();
    Tenant::query()->whereKey($tenant2->id)->update(['status' => 'suspended']);
    $this->withToken($key2)->getJson('/api/v1/conversations/conta1:x')->assertStatus(401);
});

it('ecoa o X-Request-Id do chamador e envia cabeçalhos de rate limit', function () {
    ['key' => $key] = $this->makeClient();

    $this->withToken($key)->withHeader('X-Request-Id', 'meu-id-123')
        ->getJson('/api/v1/conversations/conta1:x')
        ->assertHeader('X-Request-Id', 'meu-id-123')
        ->assertHeader('RateLimit-Limit', '600')
        ->assertHeader('RateLimit-Remaining', '599');
});

it('aplica o rate limit por chave com 429 e Retry-After', function () {
    ['key' => $key, 'client' => $client, 'tenant' => $tenant] = $this->makeClient();
    $this->asTenant($tenant, fn () => $client->forceFill(['rate_limit_per_minute' => 2])->save());

    $this->withToken($key)->getJson('/api/v1/conversations/conta1:x')->assertStatus(404);
    $this->withToken($key)->getJson('/api/v1/conversations/conta1:x')->assertStatus(404);
    $this->withToken($key)->getJson('/api/v1/conversations/conta1:x')
        ->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertHeader('Retry-After');
});

it('informa a saúde do Postgres e do Redis sem autenticação', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson(['status' => 'ok', 'checks' => ['postgres' => 'ok', 'redis' => 'ok', 'filas' => 'ok', 'scheduler' => 'desconhecido']]);
});

it('health degrada com fila atrasada e com scheduler parado', function () {
    SchedulerHeartbeat::beat();
    $this->getJson('/api/health')->assertOk()->assertJsonPath('checks.scheduler', 'ok');

    // Job pendente há 2 minutos na fila de turnos (limite: 60 s).
    $redis = Redis::connection();
    $redis->command('rpush', ['queues:turns', json_encode(['createdAt' => now()->subMinutes(2)->getTimestamp()])]);
    $this->getJson('/api/health')->assertStatus(503)
        ->assertJsonPath('status', 'degraded')->assertJsonPath('checks.filas', 'atrasada');
    $redis->command('del', ['queues:turns']);

    $this->travel(5)->minutes();
    $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('checks.scheduler', 'parado');
});

it('health informa o Reverb sem degradar quando ele está fora', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', (string) stream_socket_get_name($server, false))[1];
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => $port]);
    $this->getJson('/api/health')->assertOk()->assertJsonPath('checks.tempo_real', 'ok');

    fclose($server);
    $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('checks.tempo_real', 'fora');
});
