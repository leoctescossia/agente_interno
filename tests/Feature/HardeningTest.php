<?php

use App\Domain\Panel\Role;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Support\Panel;

it('responde com cabeçalhos de segurança na API e no painel; HSTS só em HTTPS', function () {
    $this->get('/api/health')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security');

    $this->get('/entrar')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    $this->get('https://localhost/entrar')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

it('Horizon só para admin ativo com 2FA configurado (quando obrigatório)', function () {
    $operator = Panel::user(Role::Operador);
    $admin = Panel::user(Role::Admin);

    expect(Gate::forUser($operator)->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('viewHorizon'))->toBeTrue(); // 2FA não obrigatório nos testes

    config(['ane.panel.require_mfa' => true]);
    expect(Gate::forUser($admin)->allows('viewHorizon'))->toBeFalse();
    $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    expect(Gate::forUser($admin->fresh())->allows('viewHorizon'))->toBeTrue()
        ->and(Gate::forUser(null)->allows('viewHorizon'))->toBeFalse();
});

it('com proxy confiável, o IP real do cliente vai para a auditoria', function () {
    Route::get('/_teste/ip', fn () => request()->ip())->middleware('web');

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->withHeader('X-Forwarded-For', '203.0.113.7')
        ->get('/_teste/ip')->assertSee('10.0.0.5');

    config(['ane.trusted_proxies' => '10.0.0.0/8']);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->withHeader('X-Forwarded-For', '203.0.113.7')
        ->get('/_teste/ip')->assertSee('203.0.113.7');
});
