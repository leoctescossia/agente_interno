<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\ApiClient;
use App\Filament\Pages\Simulator;
use App\Filament\Resources\Conversations\Pages\ListConversations;
use App\Filament\Resources\Deliveries\Pages\ListDeliveries;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Jobs\DeliverJob;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Actions\Testing\TestAction;
use Filament\Panel as FilamentPanel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia;

use function Pest\Livewire\livewire;

beforeEach(function () {
    ['tenant' => $this->tenant, 'client' => $this->client, 'key' => $this->key] = $this->makeClient(slug: 'empresa-a');
    ['tenant' => $this->other, 'client' => $this->otherClient] = $this->makeClient(slug: 'empresa-b');
});

it('cada página do painel abre para o admin', function () {
    $this->actingAs(Panel::user(Role::Admin));
    $conversation = $this->asTenant($this->tenant, fn () => Conversation::create(['conversation_key' => 'conta1:1', 'api_client_id' => $this->client->id]));

    foreach (['', '/conversations', '/conversations/'.$conversation->id, '/deliveries', '/flows', '/templates', '/parameters',
        '/knowledge', '/simulator', '/users', '/audit-logs'] as $path) {
        $this->get('/admin/empresa-a'.$path)->assertOk();
    }
});

it('usuário só entra nos tenants vinculados e não vê conversas de outro tenant', function () {
    $this->asTenant($this->other, fn () => Conversation::create(['conversation_key' => 'conta1:outro', 'api_client_id' => $this->otherClient->id]));
    $mine = $this->asTenant($this->tenant, fn () => Conversation::create(['conversation_key' => 'conta1:meu', 'api_client_id' => $this->client->id]));
    $theirs = $this->asTenant($this->other, fn () => Conversation::query()->sole());
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));

    $this->get('/admin/empresa-a/conversations')->assertOk();
    $this->get('/admin/empresa-b/conversations')->assertNotFound();
    $this->get('/admin/empresa-a/conversations/'.$theirs->id)->assertNotFound();

    Panel::enter($this->tenant);
    livewire(ListConversations::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
});

it('usuário inativo não entra; operador não vê usuários nem auditoria', function () {
    $this->actingAs(Panel::user(Role::Admin, ['active' => false]));
    $this->get('/admin/empresa-a')->assertForbidden();

    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));
    $this->get('/admin/empresa-a/users')->assertForbidden();
    $this->get('/admin/empresa-a/audit-logs')->assertForbidden();
});

it('2FA (app autenticador) segue ane.panel.require_mfa', function () {
    // O middleware de 2FA é registrado nas rotas no boot; aqui conferimos a configuração do painel.
    $build = fn () => (new AdminPanelProvider(app()))->panel(FilamentPanel::make());

    config(['ane.panel.require_mfa' => true]);
    expect($build()->isMultiFactorAuthenticationRequired())->toBeTrue()
        ->and($build()->getMultiFactorAuthenticationProviders())->toHaveKey('app');

    config(['ane.panel.require_mfa' => false]);
    expect($build()->isMultiFactorAuthenticationRequired())->toBeFalse();
});

it('reenvia entrega morta com motivo e auditoria', function () {
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));
    Panel::enter($this->tenant);
    $conversation = Conversation::create(['conversation_key' => 'conta1:1', 'api_client_id' => $this->client->id]);
    $delivery = Delivery::create(['conversation_id' => $conversation->id, 'api_client_id' => $this->client->id, 'delivery_seq' => 1,
        'event' => Delivery::EVENT_RESPONSE_READY, 'payload' => ['x' => 1], 'status' => DeliveryStatus::Dead, 'attempts' => 7, 'last_error' => 'http_500']);

    livewire(ListDeliveries::class)
        ->callAction(TestAction::make('redeliver')->table($delivery), ['reason' => 'sistema do cliente voltou'])
        ->assertNotified('Entrega reenfileirada.');

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Pending)
        ->and($delivery->fresh()->attempts)->toBe(0)
        ->and(AuditLog::query()->where('action', 'redeliver')->sole()->reason)->toBe('sistema do cliente voltou');
    Queue::assertPushed(DeliverJob::class, fn (DeliverJob $job) => $job->deliveryId === $delivery->id);

    livewire(ListDeliveries::class)->assertActionHidden(TestAction::make('redeliver')->table($delivery->fresh()));
});

it('admin cria usuário com perfil e tenants; a senha aparece uma vez', function () {
    $this->actingAs(Panel::user(Role::Admin));
    Panel::enter($this->tenant);

    livewire(ListUsers::class)
        ->callAction('create', ['name' => 'Ana', 'email' => 'Ana@Exemplo.com', 'role' => 'operador', 'can_reveal_pii' => true, 'tenants' => [$this->tenant->id], 'active' => true])
        ->assertHasNoActionErrors()
        ->assertNotified('Usuário criado');

    $user = User::query()->where('email', 'ana@exemplo.com')->sole();
    expect($user->role)->toBe(Role::Operador)
        ->and($user->can_reveal_pii)->toBeTrue()
        ->and($user->canAccessTenant($this->tenant))->toBeTrue()
        ->and($user->canAccessTenant($this->other))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'user')->count())->toBe(1);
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
    Panel::enter($this->tenant);

    $page = livewire(Simulator::class)
        ->set('text', '')->call('send')->assertHasErrors(['text'])
        ->set('text', 'oi, quero saber mais')->call('send')->assertHasNoErrors()
        ->assertSee('oi, quero saber mais');

    $key = $page->get('conversationKey');
    $conversation = Conversation::query()->where('conversation_key', $key)->sole();
    $client = ApiClient::query()->where('name', 'simulador')->sole();
    expect($key)->toStartWith('simulador:')
        ->and($client->callback_url)->toBeNull()
        ->and($conversation->api_client_id)->toBe($client->id)
        ->and($conversation->turns()->count())->toBe(1)
        ->and(Message::query()->where('conversation_id', $conversation->id)->sole()->content)->toBe('oi, quero saber mais');

    // Anexo pelo simulador vira anexo multipart, como na API.
    $page->set('upload', UploadedFile::fake()->createWithContent('doc.jpg', SyntheticMedia::jpeg(SyntheticMedia::card())))->call('send')->assertHasNoErrors();
    expect(MessageAttachment::query()->where('conversation_id', $conversation->id)->sole()->storage_path)->not->toBeNull();

    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->get('/admin/empresa-a/simulator')->assertForbidden();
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
