<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentPromptGeneration;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Providers\AppServiceProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    ['tenant' => $this->tenant] = $this->makeClient();
    app(TenantContext::class)->set($this->tenant);
    $this->driver = new FakeChatDriver;
    app(DriverRegistry::class)->fake(ProviderType::Anthropic, $this->driver);
    $this->conn = ProviderConnection::create(['name' => 'Anthropic', 'type' => ProviderType::Anthropic, 'api_key' => 'sk-segredo-123456']);
    $this->model = ProviderModel::create(['connection_id' => $this->conn->id, 'model' => 'claude-x', 'label' => 'Claude X', 'enabled' => true,
        'capabilities' => ['tools' => true, 'effort' => true, 'reasoning' => true]]);
    $this->base = '/painel/'.$this->tenant->slug.'/agentes';
    $this->admin = Panel::user(Role::Admin, tenant: $this->tenant);
});

function makeAgent(array $attributes = []): Agent
{
    return app(AgentService::class)->create(['name' => 'Recepção', 'role' => 'Recebe o cliente', 'instructions' => 'Cumprimente e descubra a necessidade.', ...$attributes]);
}

it('cria agente com identificador único a partir do nome e audita', function () {
    $this->actingAs($this->admin)->post($this->base, [
        'name' => 'Atendimento Inicial', 'avatar_shape' => 'flor', 'avatar_color' => '#ff8a65', 'provider_model_id' => $this->model->id,
    ])->assertRedirect();
    $this->actingAs($this->admin)->post($this->base, ['name' => 'Atendimento inicial!', 'avatar_shape' => 'gota', 'avatar_color' => '#4fbfa8'])->assertRedirect();

    expect(Agent::query()->orderBy('created_at')->pluck('key')->all())->toBe(['atendimento_inicial', 'atendimento_inicial_2'])
        ->and(AuditLog::query()->where('action', 'create_agent')->count())->toBe(2);
});

it('só aceita modelos habilitados do próprio tenant', function () {
    $disabled = ProviderModel::create(['connection_id' => $this->conn->id, 'model' => 'off', 'label' => 'Off', 'enabled' => false]);
    $agent = makeAgent();

    $this->actingAs($this->admin)->patch("{$this->base}/{$agent->id}", ['provider_model_id' => $disabled->id])->assertSessionHasErrors('provider_model_id');
    $this->actingAs($this->admin)->patch("{$this->base}/{$agent->id}", ['provider_model_id' => $this->model->id, 'fallback_model_id' => $this->model->id])
        ->assertSessionHasErrors('fallback_model_id');
    $this->actingAs($this->admin)->patch("{$this->base}/{$agent->id}", ['provider_model_id' => $this->model->id, 'tools' => ['base_conhecimento', 'inexistente']])
        ->assertSessionHasErrors('tools.1');
});

it('gera o prompt com o modelo gerador, sem pedir o contrato de saída, e guarda a geração', function () {
    makeAgent(['name' => 'Qualificação', 'role' => 'Qualifica o lead']);
    $agent = makeAgent(['tools' => ['base_conhecimento']]);
    $this->driver->push(FakeChatDriver::text("```markdown\nVocê é a Recepção.\n```"));

    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/gerar-prompt", ['generator_model_id' => $this->model->id])
        ->assertSessionHas('status');

    $agent->refresh();
    $sent = $this->driver->requests[0]['request'];
    expect($agent->prompt)->toBe('Você é a Recepção.')
        ->and($agent->prompt_mode)->toBe('gerado')
        ->and($sent->messages[0]->text)->toContain('Cumprimente e descubra')->toContain('Qualificação')->toContain('Base de conhecimento')
        ->and($sent->system)->toContain('Não escreva o formato da resposta')
        ->and(AgentPromptGeneration::query()->count())->toBe(1)
        ->and($this->tenant->fresh()->setting('agentes.modelo_gerador'))->toBe($this->model->id)
        ->and(LlmCall::query()->sole()->purpose)->toBe('gerar_prompt_agente');
});

it('falha na geração não altera o prompt e mostra o erro', function () {
    $agent = makeAgent(['prompt' => 'antigo']);
    $this->driver->push(new LlmException('sem saldo', retryable: false, httpStatus: 402));

    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/gerar-prompt", ['generator_model_id' => $this->model->id])->assertSessionHas('error');
    expect($agent->fresh()->prompt)->toBe('antigo');
});

it('publica versões imutáveis, detecta rascunho alterado e restaura', function () {
    $agent = makeAgent();
    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/publicar")->assertSessionHasErrors(['provider_model_id', 'prompt']);

    $agent->fill(['provider_model_id' => $this->model->id, 'prompt' => 'Você é v1.'])->save();
    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/publicar", ['notes' => 'primeira'])->assertSessionHas('status');
    $agent->refresh();
    expect($agent->hasUnpublishedChanges())->toBeFalse();

    $this->actingAs($this->admin)->patch("{$this->base}/{$agent->id}", ['prompt' => 'Você é v2.'])->assertRedirect();
    $agent->refresh();
    expect($agent->hasUnpublishedChanges())->toBeTrue();
    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/publicar")->assertSessionHas('status');

    $v1 = AgentVersion::query()->where('version', 1)->sole();
    expect(AgentVersion::query()->count())->toBe(2)
        ->and($agent->fresh()->publishedVersion->version)->toBe(2)
        ->and(fn () => $v1->update(['prompt' => 'x']))->toThrow(LogicException::class);

    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/versoes/{$v1->id}/restaurar")->assertRedirect();
    expect($agent->fresh()->prompt)->toBe('Você é v1.');

    $this->actingAs($this->admin)->get("{$this->base}/{$agent->id}?comparar={$v1->id}")
        ->assertInertia(fn (Assert $page) => $page->component('Agents/Index')
            ->where('selected.publishedVersion', 2)
            ->where('selected.unpublished', true)
            ->where('compare.version', 1)
            ->has('selected.versions', 2));
});

it('teste em chat usa o rascunho e devolve raciocínio e custo', function () {
    $agent = makeAgent(['provider_model_id' => $this->model->id, 'prompt' => 'Você é a Recepção.', 'effort' => 'low']);
    $this->driver->push(FakeChatDriver::text('Olá! Como posso ajudar?', reasoning: 'cumprimentar'));

    $chatId = $this->actingAs($this->admin)->postJson("{$this->base}/{$agent->id}/testar", ['text' => 'oi'])
        ->assertOk()
        ->assertJsonPath('messages.1.text', 'Olá! Como posso ajudar?')
        ->assertJsonPath('messages.1.reasoning', 'cumprimentar')
        ->assertJsonPath('chat.title', 'oi')
        ->json('chat.id');

    $sent = $this->driver->requests[0]['request'];
    expect($sent->system)->toStartWith('Você é a Recepção.')
        ->and($sent->effort)->toBe('low')
        ->and(LlmCall::query()->sole()->purpose)->toBe('teste_agente');

    // A conversa fica gravada: a próxima mensagem leva o histórico, e ela volta pela lista.
    $this->driver->push(FakeChatDriver::text('São 30 dias.'));
    $this->actingAs($this->admin)->postJson("{$this->base}/{$agent->id}/testar", ['chat_id' => $chatId, 'text' => 'e o prazo?'])->assertOk()->assertJsonCount(4, 'messages');
    expect($this->driver->requests[1]['request']->messages)->toHaveCount(3);
    $this->actingAs($this->admin)->getJson("{$this->base}/{$agent->id}/testes")->assertOk()->assertJsonCount(1, 'chats')->assertJsonPath('chats.0.count', 4);
    $this->actingAs($this->admin)->getJson("{$this->base}/{$agent->id}/testes/{$chatId}")->assertOk()->assertJsonPath('messages.3.text', 'São 30 dias.');

    // Falha do modelo fica na conversa, mas não volta como histórico.
    $this->driver->push(new LlmException('limite atingido', retryable: false));
    $this->actingAs($this->admin)->postJson("{$this->base}/{$agent->id}/testar", ['chat_id' => $chatId, 'text' => 'oi?'])->assertStatus(502)->assertJsonPath('messages.5.error', true);

    // Conversas são de cada pessoa.
    $other = Panel::user(Role::Operador, tenant: $this->tenant);
    $this->actingAs($other)->getJson("{$this->base}/{$agent->id}/testes/{$chatId}")->assertNotFound();
    $this->actingAs($other)->getJson("{$this->base}/{$agent->id}/testes")->assertJsonCount(0, 'chats');
    $this->actingAs($this->admin)->deleteJson("{$this->base}/{$agent->id}/testes/{$chatId}")->assertOk();
    $this->actingAs($this->admin)->postJson("{$this->base}/{$agent->id}/testar", ['text' => ''])->assertStatus(422);
});

it('conversa de teste aceita imagem e PDF: vão como imagem ao modelo que lê imagens', function () {
    Storage::fake((string) config('ane.media.disk'));
    $this->model->update(['capabilities' => ['tools' => true, 'vision' => true]]);
    $agent = makeAgent(['provider_model_id' => $this->model->id]);
    $url = "{$this->base}/{$agent->id}";

    // Imagem sem texto: abre a conversa com o nome do arquivo e chega ao modelo como imagem.
    $this->driver->push(FakeChatDriver::text('Recebi a foto do documento.'));
    $photo = UploadedFile::fake()->createWithContent('rg.png', SyntheticMedia::png(SyntheticMedia::card()));
    $res = $this->actingAs($this->admin)->post("$url/testar", ['file' => $photo], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('chat.title', 'rg.png')->assertJsonPath('messages.0.attachment.kind', 'imagem');
    $chatId = $res->json('chat.id');
    $first = $this->driver->requests[0]['request']->messages[0];
    expect($first->images)->toHaveCount(1)
        ->and($first->images[0]['data_uri'])->toStartWith('data:image/jpeg;base64,')
        ->and($first->text)->toContain('[Anexo do cliente: imagem rg.png]');
    $this->actingAs($this->admin)->get("$url/testes/$chatId/anexos/0/0")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->actingAs($this->admin)->get("$url/testes/$chatId/anexos/0/9")->assertNotFound();

    // PDF com texto: páginas como imagem e a camada de texto junto.
    $this->driver->push(FakeChatDriver::text('A conta vence dia 10.'));
    $pdf = UploadedFile::fake()->createWithContent('conta.pdf', SyntheticMedia::textPdf([['CONTA DE ENERGIA VENCIMENTO 10/01'], ['SEGUNDA PAGINA']]));
    $this->actingAs($this->admin)->post("$url/testar", ['chat_id' => $chatId, 'text' => 'quando vence?', 'file' => $pdf], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('messages.2.attachment.kind', 'pdf')->assertJsonPath('messages.2.attachment.totalPages', 2);
    $last = $this->driver->requests[1]['request']->messages[2];
    expect($last->images)->toHaveCount(2)
        ->and($last->text)->toContain('PDF com 2 página(s)')->toContain('CONTA DE ENERGIA')->toContain('quando vence?');

    // Arquivo que não é imagem nem PDF é recusado; apagar a conversa apaga os arquivos.
    $this->actingAs($this->admin)->post("$url/testar", ['chat_id' => $chatId, 'file' => UploadedFile::fake()->createWithContent('x.txt', 'oi')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
    $this->actingAs($this->admin)->deleteJson("$url/testes/$chatId")->assertOk();
    expect(Storage::disk((string) config('ane.media.disk'))->allFiles())->toBe([]);
});

it('modelo sem leitura de imagem recebe só a etiqueta do anexo', function () {
    Storage::fake((string) config('ane.media.disk'));
    $agent = makeAgent(['provider_model_id' => $this->model->id]);
    $this->driver->push(FakeChatDriver::text('ok'));
    $photo = UploadedFile::fake()->createWithContent('foto.jpg', SyntheticMedia::jpeg(SyntheticMedia::card()));
    $this->actingAs($this->admin)->post("{$this->base}/{$agent->id}/testar", ['text' => 'segue', 'file' => $photo], ['Accept' => 'application/json'])->assertOk();

    $sent = $this->driver->requests[0]['request']->messages[0];
    expect($sent->images)->toBe([])->and($sent->text)->toContain('não lê imagens')->toContain('segue');
});

it('operador vê e testa, mas não edita; arquivar tira da lista', function () {
    $agent = makeAgent();
    $operator = Panel::user(Role::Operador, tenant: $this->tenant);

    $this->actingAs($operator)->get($this->base.'/'.$agent->id)->assertInertia(fn (Assert $page) => $page->where('canEdit', false));
    $this->actingAs($operator)->patch("{$this->base}/{$agent->id}", ['name' => 'x'])->assertForbidden();
    $this->actingAs($operator)->post("{$this->base}/{$agent->id}/publicar")->assertForbidden();

    $this->actingAs($this->admin)->delete("{$this->base}/{$agent->id}")->assertRedirect($this->base);
    $this->actingAs($this->admin)->get($this->base.'/'.$agent->id)->assertNotFound();
    // o identificador fica livre para um novo agente
    expect(makeAgent()->key)->toBe('recepcao');
});

it('não remove conexão com modelos usados por agentes', function () {
    makeAgent(['provider_model_id' => $this->model->id]);

    $this->actingAs($this->admin)->delete('/painel/'.$this->tenant->slug.'/provedores/'.$this->conn->id)->assertSessionHas('error');
    expect(ProviderConnection::query()->count())->toBe(1);
});

it('agentes de outro tenant dão 404', function () {
    $agent = makeAgent();
    ['tenant' => $other] = $this->makeClient();
    $this->admin->tenants()->attach($other->id);

    $this->actingAs($this->admin)->get('/painel/'.$other->slug.'/agentes/'.$agent->id)->assertNotFound();
});

it('o prompt gerado considera etapas, vizinhos e campos do fluxo ativo', function () {
    $flow = AgentFlow::make();
    $flow->driver->push(FakeChatDriver::text('Você é a Recepção.'));

    $this->actingAs($this->admin)->post("{$this->base}/{$flow->agents['recepcao']->id}/gerar-prompt", ['generator_model_id' => $flow->model->id])
        ->assertSessionHas('status');

    $brief = $flow->driver->requests[0]['request']->messages[0]->text;
    expect($brief)->toContain('Qualificação')->toContain('pode_passar_a_vez_para')->toContain('Especialista')->toContain('Consumo médio (kWh)')
        ->and($flow->agents['recepcao']->fresh()->prompt_outdated)->toBeFalse();
});

it('abrir a lista de agentes já escolhe o primeiro no servidor (sem redirecionar pelo navegador)', function () {
    $this->actingAs($this->admin);
    $this->get($this->base)->assertOk(); // sem agentes, mostra a lista vazia

    $this->post($this->base, ['name' => 'Clara', 'avatar_shape' => 'gota', 'avatar_color' => '#3366aa'])->assertRedirect();
    $id = Agent::query()->where('name', 'Clara')->value('id');
    $this->get($this->base)->assertRedirect($this->base.'/'.$id);
});

it('atrás de proxy https, o redirecionamento do servidor sai em https (APP_URL https)', function () {
    $this->actingAs($this->admin);
    $this->post($this->base, ['name' => 'Clara', 'avatar_shape' => 'gota', 'avatar_color' => '#3366aa'])->assertRedirect();

    config(['app.url' => 'https://painel.exemplo.com']);
    AppServiceProvider::forceHttpsFromAppUrl();

    $this->get($this->base)->assertRedirectContains('https://');
    URL::forceScheme('http'); // não vaza para os outros testes
});
