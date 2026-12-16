<?php

use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Panel\TwoFactor;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Panel;

beforeEach(function () {
    $this->withoutVite();
    ['tenant' => $this->tenant] = $this->makeClient();
});

function totp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

it('mostra o login e manda visitante para lá', function () {
    $this->get('/painel')->assertRedirect('/entrar');
    $this->get('/entrar')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));
});

it('entra sem 2FA quando não é obrigatório e abre o primeiro tenant', function () {
    config(['ane.panel.require_mfa' => false]);
    $user = Panel::user(Role::Operador, ['password' => 'segredo-123'], $this->tenant);

    $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123'])->assertRedirect('/painel');
    $this->assertAuthenticatedAs($user);

    $this->get('/painel')->assertRedirect('/painel/'.$this->tenant->slug);
    $this->get('/painel/'.$this->tenant->slug)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->where('tenant.slug', $this->tenant->slug)
        ->where('auth.user.email', $user->email)
        ->missing('auth.user.password'));
});

it('recusa senha errada, usuário inativo e limita tentativas', function () {
    $user = Panel::user(Role::Admin, ['password' => 'segredo-123']);
    $inactive = Panel::user(Role::Admin, ['password' => 'segredo-123', 'active' => false]);

    $this->post('/entrar', ['email' => $user->email, 'password' => 'errada'])->assertSessionHasErrors('email');
    $this->post('/entrar', ['email' => $inactive->email, 'password' => 'segredo-123'])->assertSessionHasErrors('email');
    $this->assertGuest();

    foreach (range(1, 5) as $_) {
        $this->post('/entrar', ['email' => $user->email, 'password' => 'errada']);
    }
    $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('exige o código do app antes de criar a sessão e não aceita o mesmo código duas vezes', function () {
    $user = Panel::user(Role::Admin, ['password' => 'segredo-123']);
    $secret = app(TwoFactor::class)->newSecret();
    app(TwoFactor::class)->enable($user, $secret);

    $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123'])->assertRedirect('/entrar/verificacao');
    $this->assertGuest();
    $this->get('/entrar/verificacao')->assertInertia(fn (Assert $page) => $page->component('Auth/TwoFactorChallenge'));

    $this->post('/entrar/verificacao', ['code' => '000000'])->assertSessionHasErrors('code');
    $this->assertGuest();

    $code = totp($secret);
    $this->post('/entrar/verificacao', ['code' => $code])->assertRedirect('/painel');
    $this->assertAuthenticatedAs($user);

    // Reuso do mesmo código em outro login.
    $this->post('/sair');
    $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123']);
    $this->post('/entrar/verificacao', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('aceita código de recuperação uma única vez e audita o uso', function () {
    $user = Panel::user(Role::Admin, ['password' => 'segredo-123']);
    $codes = app(TwoFactor::class)->enable($user, app(TwoFactor::class)->newSecret());

    $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123']);
    $this->post('/entrar/verificacao', ['recovery_code' => $codes[0]])->assertRedirect('/painel');
    $this->assertAuthenticatedAs($user);
    expect(app(TwoFactor::class)->remainingRecoveryCodes($user->fresh()))->toBe(7)
        ->and(AuditLog::query()->where('action', 'use_recovery_code')->count())->toBe(1);

    $this->post('/sair');
    $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123']);
    $this->post('/entrar/verificacao', ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
    $this->assertGuest();
});

it('obriga a configurar o 2FA e mostra os códigos de recuperação uma vez', function () {
    config(['ane.panel.require_mfa' => true]);
    $user = Panel::user(Role::Admin);
    $this->actingAs($user);

    $this->get('/painel')->assertRedirect('/seguranca/2fa');
    $secret = null;
    $this->get('/seguranca/2fa')->assertInertia(function (Assert $page) use (&$secret) {
        $page->component('Auth/TwoFactorSetup')->where('enabled', false)->where('required', true);
        $secret = $page->toArray()['props']['secret'];
    });

    $this->post('/seguranca/2fa', ['code' => '123456'])->assertSessionHasErrors('code');
    $this->post('/seguranca/2fa', ['code' => totp($secret)])->assertRedirect('/seguranca/2fa')->assertSessionHas('recovery_codes');

    $fresh = User::query()->findOrFail($user->id);
    expect($fresh->getAppAuthenticationSecret())->toBe($secret)
        ->and(AuditLog::query()->where('action', 'enable_2fa')->count())->toBe(1);
    $this->get('/painel')->assertRedirect('/painel/'.$this->tenant->slug);
});

it('não abre tenant sem acesso', function () {
    config(['ane.panel.require_mfa' => false]);
    $other = $this->makeClient()['tenant'];
    $this->actingAs(Panel::user(Role::Leitura, [], $this->tenant));

    $this->get('/painel/'.$other->slug)->assertNotFound();
    $this->get('/painel/inexistente')->assertNotFound();
    $this->get('/painel/'.$this->tenant->slug)->assertOk()->assertInertia(fn (Assert $page) => $page->has('tenants', 1));
});

it('mostra a tela sem empresa para usuário sem tenant', function () {
    config(['ane.panel.require_mfa' => false]);
    $this->actingAs(Panel::user(Role::Leitura));

    $this->get('/painel')->assertOk()->assertInertia(fn (Assert $page) => $page->component('NoTenant'));
});
