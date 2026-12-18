<?php

use App\Domain\Ai\Providers\DriverRegistry;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Knowledge\KnowledgeFileReader;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Knowledge\Models\KnowledgeFolder;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\Providers\OpenAiProvider;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\IndexKnowledgeVersionJob;
use App\Jobs\ReadKnowledgeFileJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeChatDriver;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    Storage::fake((string) config('ane.media.disk'));
    ['tenant' => $this->tenant] = $this->makeClient();
    app(TenantContext::class)->set($this->tenant);
    $this->driver = new FakeChatDriver;
    app(DriverRegistry::class)->fake(ProviderType::Anthropic, $this->driver);
    $conn = ProviderConnection::create(['name' => 'Anthropic', 'type' => ProviderType::Anthropic, 'api_key' => 'sk-x']);
    $this->vision = ProviderModel::create(['connection_id' => $conn->id, 'model' => 'claude-v', 'label' => 'Claude V', 'enabled' => true, 'capabilities' => ['vision' => true]]);
    $this->admin = Panel::user(Role::Admin, tenant: $this->tenant);
    $this->base = '/painel/'.$this->tenant->slug.'/conhecimento';
    $this->read = function () {
        foreach (Queue::pushed(ReadKnowledgeFileJob::class) as $job) {
            app()->call([$job, 'handle']);
        }
    };
});

it('PDF com texto, sem máscara: usa a camada de texto, sem modelo, e segue para a indexação', function () {
    $pdf = UploadedFile::fake()->createWithContent('informativo.pdf', SyntheticMedia::textPdf([
        ['INFORMATIVO DE ADESAO', 'A adesao pode ser feita com conta de energia em nome de terceiro', 'desde que haja autorizacao assinada pelo titular da conta.',
            'Envie a autorizacao junto com a fatura mais recente.', 'Documentos aceitos: RG, CNH ou passaporte dentro da validade.'],
        ['PRAZOS', 'A instalacao leva ate 30 dias apos a aprovacao do cadastro', 'pela distribuidora local de energia eletrica da sua regiao.',
            'O cliente recebe a confirmacao por mensagem no WhatsApp.', 'Duvidas sobre prazos devem ser tratadas pelo atendimento.'],
    ]));
    $this->actingAs($this->admin)->post($this->base, ['title' => 'Informativo', 'category' => 'informativo', 'file' => $pdf, 'mask' => 0])->assertSessionHas('status');
    $version = KnowledgeDocumentVersion::query()->sole();
    expect($version->status)->toBe(KnowledgeDocumentVersion::EXTRACTING)->and($version->source_name)->toBe('informativo.pdf');

    ($this->read)();
    $version->refresh();
    expect($version->error)->toBeNull();
    expect($version->status)->toBe(KnowledgeDocumentVersion::INDEXING)
        ->and($version->error)->toBeNull()
        ->and($version->content)->toContain('<!-- página 1 -->')->toContain('autorizacao assinada')->toContain('ate 30 dias')
        ->and($version->source_meta['metodo'])->toBe(KnowledgeFileReader::METHOD_TEXT)
        ->and($version->source_meta['paginas'])->toBe(2)
        ->and($this->driver->requests)->toBe([]);
    Queue::assertPushed(IndexKnowledgeVersionJob::class);

    // O arquivo original fica disponível para admin (e auditado); operador não vê.
    $this->actingAs($this->admin)->get("{$this->base}/versoes/{$version->id}/arquivo")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant))->get("{$this->base}/versoes/{$version->id}/arquivo")->assertForbidden();
});

it('imagem com máscara: o modelo com visão transcreve trocando dados pessoais por marcadores', function () {
    $this->driver->push(FakeChatDriver::text("## Como é este documento\nCarteira de identidade.\n\n- Nome: [NOME]\n- CPF: [CPF]"));
    $image = UploadedFile::fake()->createWithContent('rg.png', SyntheticMedia::png(SyntheticMedia::card()));
    $this->actingAs($this->admin)->post($this->base, ['title' => 'Modelo de RG', 'category' => 'documento_identidade', 'file' => $image,
        'reader_model_id' => $this->vision->id, 'mask' => 1])->assertSessionHas('status');

    ($this->read)();
    $version = KnowledgeDocumentVersion::query()->sole();
    $sent = $this->driver->requests[0]['request'];
    expect($version->status)->toBe(KnowledgeDocumentVersion::INDEXING)
        ->and($version->content)->toContain('[CPF]')
        ->and($version->source_mime)->toBe('image/jpeg')
        ->and($version->source_meta)->toMatchArray(['metodo' => KnowledgeFileReader::METHOD_MODEL, 'mascarar' => true, 'modelo' => 'Claude V'])
        ->and($sent->system)->toContain('DADOS PESSOAIS')
        ->and($sent->messages[0]->images)->toHaveCount(1)
        ->and($this->tenant->fresh()->setting('conhecimento.modelo_leitura'))->toBe($this->vision->id);
});

it('recusa imagem sem modelo de leitura e arquivo que não é PDF nem imagem', function () {
    $image = UploadedFile::fake()->createWithContent('rg.jpg', SyntheticMedia::jpeg(SyntheticMedia::card()));
    $this->actingAs($this->admin)->post($this->base, ['title' => 'RG', 'category' => 'documento_identidade', 'file' => $image])->assertSessionHas('error');
    $this->actingAs($this->admin)->post($this->base, ['title' => 'X', 'category' => 'faq', 'file' => UploadedFile::fake()->createWithContent('a.txt', 'oi')])
        ->assertSessionHas('error');
    expect(KnowledgeDocumentVersion::query()->count())->toBe(0);
});

it('falha do modelo na leitura marca a versão como falha', function () {
    $this->driver->push(new LlmException('modelo fora do ar', retryable: false));
    $image = UploadedFile::fake()->createWithContent('fatura.jpg', SyntheticMedia::jpeg(SyntheticMedia::card()));
    $this->actingAs($this->admin)->post($this->base, ['title' => 'Fatura', 'category' => 'fatura_energia', 'file' => $image, 'reader_model_id' => $this->vision->id]);
    ($this->read)();

    $version = KnowledgeDocumentVersion::query()->sole();
    expect($version->status)->toBe(KnowledgeDocumentVersion::FAILED)->and($version->error)->toContain('modelo fora do ar');
});

it('sem OPENAI_API_KEY no .env, mídia e base usam a chave da conexão OpenAI do painel', function () {
    config(['ane.llm.openai.api_key' => null]);
    expect(fn () => OpenAiProvider::credentials())->toThrow(LlmException::class, 'Sem chave da OpenAI');

    ProviderConnection::create(['name' => 'ChatGPT', 'type' => ProviderType::OpenAi, 'api_key' => 'sk-do-painel']);
    expect(OpenAiProvider::credentials())->toBe(['sk-do-painel', (string) config('ane.llm.openai.base_url')]);

    config(['ane.llm.openai.api_key' => 'sk-do-env']);
    expect(OpenAiProvider::credentials()[0])->toBe('sk-do-env');
});

it('envio em lote: cada arquivo vira um documento, com título do nome do arquivo, e erros vêm por arquivo', function () {
    $url = "{$this->base}/lote";
    $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, SyntheticMedia::textPdf([['DOCUMENTO '.$name]]));

    $this->actingAs($this->admin)->postJson($url, ['file' => $pdf('fatura_cemig_2026.pdf'), 'category' => 'fatura_energia', 'mask' => 0])
        ->assertOk()->assertJsonPath('title', 'fatura cemig 2026')->assertJsonPath('status', KnowledgeDocumentVersion::EXTRACTING);
    $this->actingAs($this->admin)->postJson($url, ['file' => $pdf('outro.pdf'), 'title' => 'Informativo de adesão', 'category' => 'informativo'])
        ->assertOk()->assertJsonPath('title', 'Informativo de adesão');
    $this->actingAs($this->admin)->postJson($url, ['file' => UploadedFile::fake()->createWithContent('x.txt', 'oi'), 'category' => 'informativo'])
        ->assertStatus(422)->assertJsonPath('message', 'Envie um PDF ou uma imagem (JPG, PNG, WEBP, HEIC).');

    expect(KnowledgeDocument::query()->orderBy('created_at')->pluck('title')->all())->toBe(['fatura cemig 2026', 'Informativo de adesão']);
    Queue::assertPushed(ReadKnowledgeFileJob::class, 2);
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant))->postJson($url, ['file' => $pdf('a.pdf'), 'category' => 'faq'])->assertForbidden();
});

it('a categoria é ajustada ao formato (maiúsculas, espaços e acentos)', function () {
    $pdf = UploadedFile::fake()->createWithContent('p.pdf', SyntheticMedia::textPdf([['PROMPT']]));
    $this->actingAs($this->admin)->postJson("{$this->base}/lote", ['file' => $pdf, 'category' => ' Prompts da Ane '])->assertOk();
    $this->actingAs($this->admin)->post($this->base, ['title' => 'Objeções', 'category' => 'Playbook: Objeções', 'content' => 'texto'])->assertSessionHas('status');
    expect(KnowledgeDocument::query()->orderBy('created_at')->pluck('category')->all())->toBe(['prompts_da_ane', 'playbook:objecoes']);

    $this->actingAs($this->admin)->postJson("{$this->base}/lote", ['file' => $pdf, 'category' => '!!!'])
        ->assertStatus(422)->assertJsonPath('errors.category.0', 'Informe a categoria (ex.: informativo, prompt, fatura_energia).');
});

it('pastas: criar, subpasta, mover sem ciclo, apagar só vazia; documento organizado e etiquetas limpas', function () {
    $this->actingAs($this->admin)->post("{$this->base}/pastas", ['name' => 'Faturas'])->assertSessionHas('status');
    $faturas = KnowledgeFolder::query()->sole();
    $this->post("{$this->base}/pastas", ['name' => 'Cemig', 'parent_id' => $faturas->id])->assertSessionHas('status');
    $cemig = KnowledgeFolder::query()->where('name', 'Cemig')->sole();
    $this->put("{$this->base}/pastas/{$faturas->id}", ['name' => 'Faturas', 'parent_id' => $cemig->id])->assertSessionHas('error'); // ciclo

    // Documento novo já na pasta, com etiquetas.
    $this->post($this->base, ['title' => 'Conta modelo', 'category' => 'fatura_energia', 'content' => 'texto', 'folder_id' => $cemig->id, 'tags' => ' Cemig, residencial ,cemig'])
        ->assertSessionHas('status');
    $document = KnowledgeDocument::query()->sole();
    expect($document->folder_id)->toBe($cemig->id)->and($document->tags)->toBe(['cemig', 'residencial']);

    $this->delete("{$this->base}/pastas/{$cemig->id}")->assertSessionHas('error'); // não está vazia
    $this->put("{$this->base}/{$document->id}/organizar", ['folder_id' => $faturas->id, 'tags' => ['Cemig', 'Exemplo']])->assertSessionHas('status');
    expect($document->fresh()->folder_id)->toBe($faturas->id)->and($document->fresh()->tags)->toBe(['cemig', 'exemplo']);
    $this->delete("{$this->base}/pastas/{$cemig->id}")->assertSessionHas('status');

    // Lote com pasta e etiquetas.
    $pdf = UploadedFile::fake()->createWithContent('a.pdf', SyntheticMedia::textPdf([['A']]));
    $this->postJson("{$this->base}/lote", ['file' => $pdf, 'category' => 'prompt', 'folder_id' => $faturas->id, 'tags' => 'interno, ane'])->assertOk();
    $batch = KnowledgeDocument::query()->where('category', 'prompt')->sole();
    expect($batch->folder_id)->toBe($faturas->id)->and($batch->tags)->toBe(['interno', 'ane']);

    $this->get($this->base)->assertInertia(fn ($p) => $p->has('folders', 1)->where('tagsInUse', ['ane', 'cemig', 'exemplo', 'interno'])->where('documents.0.tags', fn ($t) => is_iterable($t)));
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant))->post("{$this->base}/pastas", ['name' => 'X'])->assertForbidden();
});
