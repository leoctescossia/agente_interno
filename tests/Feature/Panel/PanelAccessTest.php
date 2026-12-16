<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\ApiClient;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Jobs\DeliverJob;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    Queue::fake();
    ['tenant' => $this->tenant, 'client' => $this->client, 'key' => $this->key] = $this->makeClient(slug: 'empresa-a');
    ['tenant' => $this->other, 'client' => $this->otherClient] = $this->makeClient(slug: 'empresa-b');
});

it('cada página do painel abre para o admin; o painel antigo redireciona', function () {
    $this->actingAs(Panel::user(Role::Admin));
    $conversation = $this->asTenant($this->tenant, fn () => Conversation::create(['conversation_key' => 'conta1:1', 'api_client_id' => $this->client->id]));

    foreach (['', '/agentes', '/fluxos', '/execucoes', '/simulador', '/conversas', '/conversas/'.$conversation->id, '/entregas',
        '/conhecimento', '/custos', '/provedores', '/usuarios', '/auditoria'] as $path) {
        $this->get('/painel/empresa-a'.$path)->assertOk();
    }
    $this->get('/admin')->assertRedirect('/painel');
});

it('usuário só entra nos tenants vinculados e não vê conversas de outro tenant', function () {
    $theirs = $this->asTenant($this->other, fn () => Conversation::create(['conversation_key' => 'conta1:outro', 'api_client_id' => $this->otherClient->id]));
    $this->asTenant($this->tenant, fn () => Conversation::create(['conversation_key' => 'conta1:meu', 'api_client_id' => $this->client->id]));
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));

    $this->get('/painel/empresa-a/conversas')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('conversations.data', 1)->where('conversations.data.0.key', 'conta1:meu'));
    $this->get('/painel/empresa-b/conversas')->assertNotFound();
    $this->get('/painel/empresa-a/conversas/'.$theirs->id)->assertNotFound();
});

it('usuário inativo não entra; operador não vê usuários nem auditoria; leitura não usa o simulador', function () {
    $this->actingAs(Panel::user(Role::Admin, ['active' => false]));
    $this->get('/painel/empresa-a')->assertRedirect(route('login'));
    $this->assertGuest();

    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));
    $this->get('/painel/empresa-a/usuarios')->assertForbidden();
    $this->get('/painel/empresa-a/auditoria')->assertForbidden();

    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->get('/painel/empresa-a/simulador')->assertForbidden();
});

it('reenvia entrega morta com motivo e auditoria', function () {
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));
    $delivery = $this->asTenant($this->tenant, function () {
        $conversation = Conversation::create(['conversation_key' => 'conta1:1', 'api_client_id' => $this->client->id]);

        return Delivery::create(['conversation_id' => $conversation->id, 'api_client_id' => $this->client->id, 'delivery_seq' => 1,
            'event' => Delivery::EVENT_RESPONSE_READY, 'payload' => ['x' => 1], 'status' => DeliveryStatus::Dead, 'attempts' => 7, 'last_error' => 'http_500']);
    });

    $this->get('/painel/empresa-a/entregas?ver='.$delivery->id)->assertInertia(fn (Assert $page) => $page->component('Deliveries/Index')
        ->where('dead', 1)->where('selected.payload', ['x' => 1])->where('deliveries.data.0.redeliverable', true));

    $this->post("/painel/empresa-a/entregas/{$delivery->id}/reenviar", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/painel/empresa-a/entregas/{$delivery->id}/reenviar", ['reason' => 'sistema do cliente voltou'])->assertSessionHas('status', 'Entrega reenfileirada.');

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Pending)
        ->and($delivery->fresh()->attempts)->toBe(0)
        ->and(AuditLog::query()->where('action', 'redeliver')->sole()->reason)->toBe('sistema do cliente voltou');
    Queue::assertPushed(DeliverJob::class, fn (DeliverJob $job) => $job->deliveryId === $delivery->id);

    $this->post("/painel/empresa-a/entregas/{$delivery->id}/reenviar", ['reason' => 'de novo'])->assertSessionHas('error');
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant))
        ->post("/painel/empresa-a/entregas/{$delivery->id}/reenviar", ['reason' => 'x'])->assertForbidden();
});

it('admin cria e edita usuário com perfil e tenants; a senha aparece uma vez', function () {
    $admin = Panel::user(Role::Admin);
    $this->actingAs($admin)->post('/painel/empresa-a/usuarios', [
        'name' => 'Ana', 'email' => 'Ana@Exemplo.com', 'role' => 'operador', 'can_reveal_pii' => true, 'tenants' => [$this->tenant->id], 'active' => true,
    ])->assertSessionHas('result', fn (array $r) => strlen($r['password']) === 20 && $r['email'] === 'ana@exemplo.com');

    $user = User::query()->where('email', 'ana@exemplo.com')->sole();
    expect($user->role)->toBe(Role::Operador)
        ->and($user->can_reveal_pii)->toBeTrue()
        ->and($user->canAccessTenant($this->tenant))->toBeTrue()
        ->and($user->canAccessTenant($this->other))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'user')->count())->toBe(1);

    $this->put("/painel/empresa-a/usuarios/{$user->id}", ['name' => 'Ana', 'email' => 'ana@exemplo.com', 'role' => 'leitura', 'active' => false, 'tenants' => []])
        ->assertSessionHas('status');
    expect($user->fresh()->role)->toBe(Role::Leitura)->and($user->fresh()->active)->toBeFalse();

    // O admin não se rebaixa nem se desativa.
    $this->put("/painel/empresa-a/usuarios/{$admin->id}", ['name' => 'Eu', 'email' => $admin->email, 'role' => 'leitura', 'active' => false]);
    expect($admin->fresh()->role)->toBe(Role::Admin)->and($admin->fresh()->active)->toBeTrue();

    $this->get('/painel/empresa-a/auditoria')->assertInertia(fn (Assert $page) => $page->component('Audit/Index')->where('logs.total', 3));
});

it('ane:user:create cria usuário e mostra a senha', function () {
    $this->artisan('ane:user:create', ['email' => 'op@exemplo.com', 'name' => 'Op', '--role' => 'operador', '--tenant' => ['empresa-a']])
        ->expectsOutputToContain('Senha inicial')
        ->assertSuccessful();
    $this->artisan('ane:user:create', ['email' => 'x@exemplo.com', 'name' => 'X', '--tenant' => ['nao-existe']])->assertFailed();

    expect(User::query()->where('email', 'op@exemplo.com')->sole()->tenants->pluck('slug')->all())->toBe(['empresa-a']);
});

it('simulador manda mensagem pelo pipeline da API com cliente interno sem callback', function () {
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));

    $this->post('/painel/empresa-a/simulador', ['text' => ''])->assertSessionHasErrors('text');
    $this->post('/painel/empresa-a/simulador', ['text' => 'oi, quero saber mais'])->assertSessionHasNoErrors();

    $page = $this->get('/painel/empresa-a/simulador')->assertInertia(fn (Assert $p) => $p->component('Simulator/Index')
        ->where('messages.0.text', 'oi, quero saber mais')->where('waiting', true));
    $key = $page->viewData('page')['props']['conversationKey'];
    [$conversation, $client] = $this->asTenant($this->tenant, fn () => [
        Conversation::query()->where('conversation_key', $key)->sole(), ApiClient::query()->where('name', 'simulador')->sole(),
    ]);
    expect($key)->toStartWith('simulador:')
        ->and($client->callback_url)->toBeNull()
        ->and($conversation->api_client_id)->toBe($client->id)
        ->and($this->asTenant($this->tenant, fn () => $conversation->turns()->count()))->toBe(1);

    // Anexo pelo simulador vira anexo multipart, como na API.
    $this->post('/painel/empresa-a/simulador', ['file' => UploadedFile::fake()->createWithContent('doc.jpg', SyntheticMedia::jpeg(SyntheticMedia::card()))])->assertSessionHasNoErrors();
    expect($this->asTenant($this->tenant, fn () => MessageAttachment::query()->where('conversation_id', $conversation->id)->sole()->storage_path))->not->toBeNull();

    // Nova conversa troca a chave.
    $this->post('/painel/empresa-a/simulador/nova');
    expect($this->get('/painel/empresa-a/simulador')->viewData('page')['props']['conversationKey'])->not->toBe($key);
});

it('pré-visualização de anexo só com URL assinada, do mesmo usuário e tenant, e registra o acesso', function () {
    $user = Panel::user(Role::Leitura, tenant: $this->tenant);
    $attachment = $this->asTenant($this->tenant, function () {
        $conversation = Conversation::create(['conversation_key' => 'conta1:1', 'api_client_id' => $this->client->id]);
        $message = Message::create(['conversation_id' => $conversation->id, 'seq' => 1, 'direction' => 'in', 'role' => 'cliente', 'received_at' => now()]);
        Storage::disk('media')->put('x/doc.jpg', 'conteudo');

        return MessageAttachment::create(['conversation_id' => $conversation->id, 'message_id' => $message->id, 'external_id' => 'a1', 'kind' => 'image',
            'detected_mime' => 'image/jpeg', 'storage_disk' => 'media', 'storage_path' => 'x/doc.jpg', 'status' => 'analyzed']);
    });
    $url = AttachmentPreviewController::signedUrl($attachment, $user);

    $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect(AuditLog::query()->where('action', 'preview_file')->sole()->user_id)->toBe($user->id);

    $this->actingAs($user)->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->other))->get($url)->assertForbidden();
    $this->travel(6)->minutes();
    $this->actingAs($user)->get($url)->assertForbidden();
});

it('custos e início mostram os números do tenant', function () {
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->get('/painel/empresa-a/custos?dias=7')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Costs/Index')->where('days', 7)->where('total', 0));
    $this->get('/painel/empresa-a')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard')
        ->where('stats.deadDeliveries', 0)->where('setup', ['providers' => false, 'agents' => false, 'workflow' => false]));
});
