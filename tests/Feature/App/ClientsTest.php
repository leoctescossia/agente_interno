<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Http\Api\Webhook\ChatPayload;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Panel;

beforeEach(function () {
    ['tenant' => $this->tenant, 'client' => $this->apiClient] = $this->makeClient(slug: 'empresa-a');
    ['tenant' => $this->other, 'client' => $this->otherClient] = $this->makeClient(slug: 'empresa-b');
    Storage::fake('media');

    // Ana mandou uma foto do documento e o agente guardou nome e CPF; Beto não tem nada guardado.
    [$this->ana, $this->beto, $this->photo] = $this->asTenant($this->tenant, function () {
        $ana = tap(Conversation::create(['conversation_key' => 'wh-x:8-5584999990001', 'api_client_id' => $this->apiClient->id]), fn ($c) => $c->forceFill(['last_inbound_at' => now()])->save());
        $beto = tap(Conversation::create(['conversation_key' => 'wh-x:8-5584999990002', 'api_client_id' => $this->apiClient->id]), fn ($c) => $c->forceFill(['last_inbound_at' => now()->subDay()])->save());
        Conversation::create(['conversation_key' => 'simulador:abc', 'api_client_id' => $this->apiClient->id]);
        ConversationStateRecord::create(['conversation_id' => $ana->id, 'etapa' => 'qualificacao', 'version' => 1, 'core' => [], 'dados' => [
            'nome_cliente' => ['valor' => 'Ana Maria Souza', 'fonte' => 'declarado', 'confianca' => 0.9],
            'cpf' => ['valor' => '123.456.789-09', 'fonte' => 'extraido', 'confianca' => 0.8],
        ]]);
        $message = Message::create(['conversation_id' => $ana->id, 'seq' => 1, 'direction' => 'in', 'role' => 'cliente', 'content' => 'segue meu documento', 'received_at' => now(), 'caller_context' => ['nome_contato' => 'Aninha WhatsApp']]);
        Storage::disk('media')->put('x/rg.jpg', 'conteudo');
        $photo = MessageAttachment::create(['conversation_id' => $ana->id, 'message_id' => $message->id, 'external_id' => 'a1', 'kind' => 'image', 'filename' => 'rg.jpg',
            'detected_mime' => 'image/jpeg', 'storage_disk' => 'media', 'storage_path' => 'x/rg.jpg', 'status' => 'analyzed']);
        MediaAnalysis::create(['conversation_id' => $ana->id, 'attachment_id' => $photo->id, 'page' => 1, 'pipeline_version' => 'v1', 'status' => 'done', 'classification' => 'documento_identidade',
            'fields' => ['nome' => ['value' => 'ANA MARIA SOUZA']], 'validations' => [], 'quality' => [], 'problems' => ['foto cortada'], 'signals' => [], 'stages' => []]);
        StateEvent::create(['conversation_id' => $ana->id, 'path' => 'dados.nome_cliente', 'before' => null, 'after' => ['valor' => 'Ana Maria Souza'], 'accepted' => true, 'origin' => 'agente', 'reason' => 'cliente informou']);

        return [$ana, $beto, $photo];
    });
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
});

it('lista os clientes reais, com nome guardado, nome do chat e quantidade de arquivos, sem o simulador', function () {
    $this->get('/painel/empresa-a/clientes')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Clients/Index')
        ->has('clients.data', 2)
        ->where('clients.data.0.name', 'Ana Maria Souza')->where('clients.data.0.contactName', 'Aninha WhatsApp')
        ->where('clients.data.0.phone', '5584999990001')->where('clients.data.0.files', 1)->where('clients.data.0.fields', 2)
        ->where('clients.data.1.name', null));
});

it('busca por nome, CPF com ou sem pontuação, nome do chat e telefone, mesmo com os dados criptografados', function () {
    foreach (['maria souza', 'ANA MARIA', '12345678909', '123.456.789', 'aninha', '99990001'] as $q) {
        $this->get('/painel/empresa-a/clientes?'.http_build_query(['q' => $q]))->assertInertia(fn (Assert $page) => $page->has('clients.data', 1)->where('clients.data.0.id', $this->ana->id));
    }
    $this->get('/painel/empresa-a/clientes?q=inexistente')->assertInertia(fn (Assert $page) => $page->has('clients.data', 0));
    $this->get('/painel/empresa-a/clientes?arquivos=1')->assertInertia(fn (Assert $page) => $page->has('clients.data', 1));
});

it('a ficha mostra os dados guardados e o que ainda falta, os arquivos com a leitura, as mensagens e o histórico', function () {
    $this->get('/painel/empresa-a/clientes/'.$this->ana->id)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Clients/Show')
        ->where('client.name', 'Ana Maria Souza')->where('client.contact.nome_contato', 'Aninha WhatsApp')
        ->where('fields', fn ($f) => collect($f)->firstWhere('key', 'cpf')['value'] === '123.456.789-09' && collect($f)->firstWhere('key', 'cpf')['source'] === 'extraido')
        ->has('files', 1)->where('files.0.filename', 'rg.jpg')->where('files.0.available', true)
        ->where('files.0.analyses.0.classification', 'documento_identidade')->where('files.0.analyses.0.problems', ['foto cortada'])
        ->where('files.0.analyses.0.fields.nome.value', 'ANA MARIA SOUZA')
        ->has('messages', 1)->where('messages.0.text', 'segue meu documento')
        ->has('history', 1)->where('history.0.after', 'Ana Maria Souza'));
    // Cliente de outra empresa e simulador não abrem.
    $this->asTenant($this->other, fn () => Conversation::create(['conversation_key' => 'wh-y:1-5511900000000', 'api_client_id' => $this->otherClient->id]));
    $this->get('/painel/empresa-a/clientes/'.$this->asTenant($this->other, fn () => Conversation::query()->sole()->id))->assertNotFound();
});

it('baixa o arquivo original por URL assinada e registra o download na auditoria', function () {
    $user = Panel::user(Role::Leitura, tenant: $this->tenant);
    $url = AttachmentPreviewController::signedUrl($this->photo, $user, download: true);

    $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=rg.jpg');
    expect(AuditLog::query()->where('action', 'preview_file')->sole()->reason)->toBe('download');
    // A URL de ver não baixa.
    $this->actingAs($user)->get(AttachmentPreviewController::signedUrl($this->photo, $user))->assertOk()->assertHeader('Content-Disposition', 'inline');
});

it('exporta o CSV com uma coluna por dado guardado, protegido contra fórmula de planilha', function () {
    $this->asTenant($this->tenant, fn () => ConversationStateRecord::query()->where('conversation_id', $this->beto->id)->doesntExist()
        && ConversationStateRecord::create(['conversation_id' => $this->beto->id, 'etapa' => 'novo', 'version' => 1, 'core' => [], 'dados' => ['nome_cliente' => ['valor' => '=HYPERLINK("http://x")', 'fonte' => 'declarado']]]));

    $csv = $this->get('/painel/empresa-a/clientes/exportar')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();

    expect($csv)->toContain('Telefone;Nome;')->toContain('5584999990001;"Ana Maria Souza";"Aninha WhatsApp"')->toContain('123.456.789-09')
        ->toContain("'=HYPERLINK")->not->toContain(';=HYPERLINK');
    $this->get('/painel/empresa-a/clientes/exportar?q=ana')->assertOk();
});

it('o nome do contato que o chat manda no webhook fica guardado para a ficha', function () {
    $webhook = tap(new TeamWebhook, fn ($w) => $w->forceFill(['id' => '11111111-2222-3333-4444-555555555555']));
    $read = fn (array $over) => ChatPayload::read(array_replace_recursive(['messages' => [['id' => 'm1', 'type' => 'text', 'body' => 'oi', 'sent_at' => '2026-12-21T10:00:00-03:00']],
        'contact' => ['wa_id' => '5584999990009', 'ai_enabled' => true], 'number' => ['id' => 8]], $over), $webhook)->messages[0];

    expect($read(['contact' => ['name' => '  Carla  '], 'number' => ['label' => 'Linha 1']])['context'])->toBe(['nome_contato' => 'Carla', 'numero_atendimento' => 'Linha 1'])
        ->and($read([]))->not->toHaveKey('context');
});
