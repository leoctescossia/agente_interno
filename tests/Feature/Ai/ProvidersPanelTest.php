<?php

use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\ModelCatalog;
use App\Domain\Ai\Providers\ModelInfo;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeChatDriver;
use Tests\Support\Panel;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    ['tenant' => $this->tenant] = $this->makeClient();
    app(TenantContext::class)->set($this->tenant);
    $this->driver = new FakeChatDriver;
    app(DriverRegistry::class)->fake(ProviderType::Anthropic, $this->driver);
    app(DriverRegistry::class)->fake(ProviderType::OpenRouter, $this->driver);
    $this->base = '/painel/'.$this->tenant->slug;
});

function fakeConnection(ProviderType $type = ProviderType::Anthropic): ProviderConnection
{
    return ProviderConnection::create(['name' => 'Conexão '.$type->value, 'type' => $type, 'api_key' => 'sk-segredo-123456']);
}

it('gateway registra a chamada com provedor, custo pelo preço do modelo e cache', function () {
    $conn = fakeConnection();
    $model = ProviderModel::create(['connection_id' => $conn->id, 'model' => 'claude-x', 'label' => 'X', 'enabled' => true,
        'input_per_mtok_micros' => 4_000_000, 'cached_input_per_mtok_micros' => 400_000, 'output_per_mtok_micros' => 20_000_000]);
    $this->driver->push(FakeChatDriver::text('olá', input: 1_000_000, output: 100_000));

    $result = app(ChatGateway::class)->chat($model, new ChatRequest('s', [ChatMessage::user('oi')]), new ChatCallContext('teste'));

    // 1M de entrada × US$4 + 100 mil de saída × US$20 = US$6
    expect($result->costMicros)->toBe(6_000_000);
    $call = LlmCall::query()->sole();
    expect($call->status)->toBe('ok')
        ->and($call->cost_micros)->toBe(6_000_000)
        ->and($call->getAttribute('provider'))->toBe('anthropic')
        ->and($call->getAttribute('provider_model_id'))->toBe($model->id);
});

it('gateway usa o custo informado pelo provedor quando o modelo não tem preço, e registra falhas', function () {
    $conn = fakeConnection(ProviderType::OpenRouter);
    $model = ProviderModel::create(['connection_id' => $conn->id, 'model' => 'm', 'label' => 'M']);
    $this->driver->push(FakeChatDriver::text('a')->withCost(1234, 0));
    $this->driver->push(new LlmException('caiu', retryable: true, httpStatus: 503));

    expect(app(ChatGateway::class)->chat($model, new ChatRequest('s', [ChatMessage::user('oi')]), new ChatCallContext('t'))->costMicros)->toBe(1234);
    expect(fn () => app(ChatGateway::class)->chat($model, new ChatRequest('s', [ChatMessage::user('oi')]), new ChatCallContext('t')))->toThrow(LlmException::class);
    expect(LlmCall::query()->where('status', 'error')->value('error'))->toBe('caiu');
});

it('gateway pede JSON por instrução quando o modelo não tem saída estruturada e respeita o teto de saída', function () {
    $conn = fakeConnection();
    $model = ProviderModel::create(['connection_id' => $conn->id, 'model' => 'm', 'label' => 'M', 'max_output_tokens' => 500, 'capabilities' => ['tools' => false]]);

    app(ChatGateway::class)->chat($model, new ChatRequest('Base', [ChatMessage::user('oi')], outputSchema: ['type' => 'object'], maxOutputTokens: 9000), new ChatCallContext('t'));

    $sent = $this->driver->requests[0]['request'];
    expect($sent->system)->toStartWith('Base')->toContain('JSON Schema')
        ->and($sent->maxOutputTokens)->toBe(500);
});

it('sincroniza o catálogo preservando modelos editados e marcando os que sumiram', function () {
    $conn = fakeConnection();
    $this->driver->catalog = [
        new ModelInfo('a', 'A', ['tools' => true], 1000, prices: ['input' => 1, 'output' => 2]),
        new ModelInfo('b', 'B'),
    ];
    $r = app(ModelCatalog::class)->sync($conn);
    expect($r)->toBe(['added' => 2, 'updated' => 0, 'unavailable' => 0])
        ->and($conn->fresh()->status)->toBe('ok');

    ProviderModel::query()->where('model', 'a')->update(['label' => 'Meu A', 'customized' => true]);
    $this->driver->catalog = [new ModelInfo('a', 'A novo', prices: ['input' => 9, 'output' => 9])];
    $r = app(ModelCatalog::class)->sync($conn);

    expect($r['unavailable'])->toBe(1)
        ->and(ProviderModel::query()->where('model', 'a')->value('label'))->toBe('Meu A')
        ->and(ProviderModel::query()->where('model', 'a')->value('input_per_mtok_micros'))->toBe(1)
        ->and(ProviderModel::query()->where('model', 'b')->value('available'))->toBeFalse();
});

it('só admin abre provedores; a chave nunca vai para a página', function () {
    fakeConnection();
    $this->actingAs(Panel::user(Role::Operador, [], $this->tenant));
    $this->get($this->base.'/provedores')->assertForbidden();

    $this->actingAs(Panel::user(Role::Admin));
    $response = $this->get($this->base.'/provedores')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Providers/Index')
        ->has('connections', 1)
        ->where('connections.0.maskedKey', 'sk-s••••3456'));
    expect($response->getContent())->not->toContain('sk-segredo-123456');
});

it('cria conexão, lista modelos e audita sem gravar a chave no log', function () {
    $this->actingAs(Panel::user(Role::Admin));
    $this->driver->catalog = [new ModelInfo('claude-x', 'Claude X')];

    $this->post($this->base.'/provedores', ['name' => 'Minha Anthropic', 'type' => 'anthropic', 'api_key' => 'sk-ant-novo'])
        ->assertRedirect()->assertSessionHas('status');

    $conn = ProviderConnection::query()->sole();
    expect($conn->api_key)->toBe('sk-ant-novo')
        ->and(DB::table('provider_connections')->value('api_key'))->not->toContain('sk-ant-novo')
        ->and($conn->models()->count())->toBe(1);
    $log = AuditLog::query()->where('action', 'create_provider')->sole();
    expect(json_encode($log->after))->not->toContain('sk-ant-novo');

    // Compatível exige endereço; tipo não muda; chave em branco mantém a atual.
    $this->post($this->base.'/provedores', ['name' => 'Local', 'type' => 'openai_compatible'])->assertSessionHasErrors('base_url');
    $this->put($this->base.'/provedores/'.$conn->id, ['name' => 'Renomeada', 'api_key' => ''])->assertRedirect();
    expect($conn->fresh()->name)->toBe('Renomeada')->and($conn->fresh()->api_key)->toBe('sk-ant-novo');
    $this->put($this->base.'/provedores/'.$conn->id, ['name' => 'X', 'type' => 'openai'])->assertSessionHasErrors('type');
});

it('mostra o erro do provedor quando a listagem falha, mas mantém a conexão', function () {
    $this->actingAs(Panel::user(Role::Admin));
    $failing = new class extends FakeChatDriver
    {
        public function models(ProviderConnection $connection): array
        {
            throw new LlmException('Anthropic respondeu 401: invalid x-api-key', false, 401);
        }
    };
    app(DriverRegistry::class)->fake(ProviderType::Anthropic, $failing);

    $this->post($this->base.'/provedores', ['name' => 'A', 'type' => 'anthropic', 'api_key' => 'ruim'])->assertSessionHas('error');
    expect(ProviderConnection::query()->sole()->status)->toBe('error');
});

it('edita modelo (preço em US$ vira micro-USD e marca como editado) e testa o modelo', function () {
    $this->actingAs(Panel::user(Role::Admin));
    $conn = fakeConnection();
    $model = ProviderModel::create(['connection_id' => $conn->id, 'model' => 'claude-x', 'label' => 'X']);

    $this->patch($this->base.'/modelos/'.$model->id, ['enabled' => true])->assertRedirect();
    expect($model->fresh()->enabled)->toBeTrue()->and($model->fresh()->customized)->toBeFalse();

    $this->patch($this->base.'/modelos/'.$model->id, ['prices' => ['input' => '2.5', 'output' => 10, 'cached_input' => null], 'capabilities' => ['vision' => true]])->assertRedirect();
    $fresh = $model->fresh();
    expect($fresh->input_per_mtok_micros)->toBe(2_500_000)
        ->and($fresh->output_per_mtok_micros)->toBe(10_000_000)
        ->and($fresh->capabilities['vision'])->toBeTrue()
        ->and($fresh->customized)->toBeTrue();

    $this->driver->push(FakeChatDriver::text('Olá, sou o X', 'pensando'));
    $this->post($this->base.'/modelos/'.$model->id.'/testar')->assertSessionHas('result', fn ($r) => $r['text'] === 'Olá, sou o X' && $r['reasoning'] === 'pensando');
});

it('não vê nem altera conexão de outro tenant', function () {
    $other = $this->makeClient()['tenant'];
    $foreign = app(TenantContext::class)->runAs($other, fn () => fakeConnection());
    $this->actingAs(Panel::user(Role::Admin));

    $this->put($this->base.'/provedores/'.$foreign->id, ['name' => 'invadido'])->assertNotFound();
    $this->delete($this->base.'/provedores/'.$foreign->id)->assertNotFound();
});
