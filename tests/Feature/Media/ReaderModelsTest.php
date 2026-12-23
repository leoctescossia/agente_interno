<?php

use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmGateway;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Llm\Providers\OpenAiProvider;
use App\Domain\Media\ReaderModels;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Http;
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
});

function readerModel(bool $vision = true): ProviderModel
{
    $connection = ProviderConnection::create(['name' => 'Leitura', 'type' => ProviderType::Anthropic, 'api_key' => 'sk-teste-123456']);

    return ProviderModel::create(['connection_id' => $connection->id, 'model' => 'claude-x', 'label' => 'X', 'enabled' => true,
        'capabilities' => ['vision' => $vision, 'structured_output' => true]]);
}

function choose(object $tenant, string $key, mixed $value): void
{
    $settings = $tenant->settings;
    data_set($settings, $key, $value);
    $tenant->forceFill(['settings' => $settings])->save();
}

function mediaRequest(): LlmRequest
{
    return new LlmRequest('media', 'midia.classificacao', [['role' => 'system', 'text' => 'Classifique.'], ['role' => 'user', 'text' => 'Veja a imagem.']],
        schema: ['type' => 'object'], images: [['data_uri' => 'data:image/jpeg;base64,AAAA', 'detail' => 'low']]);
}

it('lê a imagem pelo modelo escolhido, sem chamar a OpenAI', function () {
    Http::fake();
    $model = readerModel();
    choose($this->tenant, ReaderModels::IMAGE, $model->id);
    $this->driver->push(FakeChatDriver::text('{"tipo":"fatura_energia"}'));

    $response = app(LlmGateway::class)->call(mediaRequest(), new LlmCallContext);

    expect($response->json)->toBe(['tipo' => 'fatura_energia'])
        ->and(LlmCall::query()->sole()->purpose)->toBe('midia.classificacao');
    Http::assertNothingSent();
});

it('não cai na OpenAI quando o modelo escolhido deixa de valer', function () {
    Http::fake();
    $model = readerModel();
    choose($this->tenant, ReaderModels::IMAGE, $model->id);
    $model->forceFill(['enabled' => false])->save();

    expect(fn () => app(LlmGateway::class)->call(mediaRequest(), new LlmCallContext))->toThrow(LlmException::class, 'não está mais disponível');
    Http::assertNothingSent();
});

it('transcreve pela conexão escolhida, com language e sem chave no serviço local', function () {
    Http::fake(['*' => Http::response(['text' => 'oi'])]);
    $connection = new ProviderConnection(['name' => 'Whisper', 'type' => ProviderType::OpenAiCompatible, 'base_url' => 'http://whisper.local/v1']);

    (new OpenAiProvider)->transcribe('OggS', 'audio.ogg', 'whisper-1', $connection);

    Http::assertSent(fn ($r) => $r->url() === 'http://whisper.local/v1/audio/transcriptions' && ! $r->hasHeader('Authorization')
        && str_contains($r->body(), 'name="language"') && ! str_contains($r->body(), 'name="languages'));
});

it('salva as escolhas em Configurações e recusa modelo que não lê imagens', function () {
    $blind = readerModel(vision: false);
    $seeing = ProviderModel::create(['connection_id' => $blind->connection_id, 'model' => 'claude-y', 'label' => 'Y', 'enabled' => true, 'capabilities' => ['vision' => true]]);
    $openai = ProviderConnection::create(['name' => 'OpenAI', 'type' => ProviderType::OpenAi, 'api_key' => 'sk-teste-123456']);
    $url = '/painel/'.$this->tenant->slug.'/configuracoes';
    $this->actingAs(Panel::user(tenant: $this->tenant));

    $this->put($url, ['readers' => ['image_model_id' => $blind->id]])->assertSessionHasErrors('readers.image_model_id');
    $this->put($url, ['readers' => ['audio_connection_id' => $blind->connection_id, 'audio_model' => 'whisper-1']])->assertSessionHasErrors('readers.audio_connection_id');
    $this->put($url, ['readers' => ['image_model_id' => $seeing->id]])->assertSessionHasNoErrors();
    $this->put($url, ['readers' => ['audio_connection_id' => $openai->id, 'audio_model' => 'whisper-1']])->assertSessionHasNoErrors();

    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('readers.imageModelId', $seeing->id)
        ->where('readers.audioConnectionId', $openai->id)->where('readers.audioModel', 'whisper-1')->has('readers.imageModels', 1));
});
