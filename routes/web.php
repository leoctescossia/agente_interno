<?php

use App\Http\Controllers\App\AuthController;
use App\Http\Controllers\App\PanelController;
use App\Http\Controllers\App\TwoFactorController;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Http\Middleware\EnsurePanelUser;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetAppTenant;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('panel.home'));

// Painel React (docs/AGENTES.md §10). O Filament segue em /admin até a fase F.
Route::middleware(HandleInertiaRequests::class)->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('/entrar', [AuthController::class, 'show'])->name('login');
        Route::post('/entrar', [AuthController::class, 'login'])->name('login.attempt');
        Route::get('/entrar/verificacao', [AuthController::class, 'showTwoFactor'])->name('login.two-factor');
        Route::post('/entrar/verificacao', [AuthController::class, 'verifyTwoFactor'])->name('login.two-factor.verify');
    });

    Route::middleware(['auth', EnsurePanelUser::class.':basic'])->group(function (): void {
        Route::post('/sair', [AuthController::class, 'logout'])->name('logout');
        Route::get('/seguranca/2fa', [TwoFactorController::class, 'show'])->name('security.two-factor');
        Route::post('/seguranca/2fa', [TwoFactorController::class, 'confirm'])->name('security.two-factor.confirm');
        Route::post('/seguranca/2fa/codigos', [TwoFactorController::class, 'regenerate'])->name('security.two-factor.regenerate');
    });

    Route::middleware(['auth', EnsurePanelUser::class])->group(function (): void {
        Route::get('/painel', [PanelController::class, 'index'])->name('panel.home');

        Route::prefix('/painel/{tenant}')->middleware(SetAppTenant::class)->group(function (): void {
            Route::get('/', [PanelController::class, 'dashboard'])->name('panel.dashboard');
        });
    });
});

// Pré-visualização de anexos do painel: URL assinada de 5 minutos + sessão do painel + acesso ao tenant.
Route::get('/admin-files/{tenant}/{attachment}', AttachmentPreviewController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('panel.attachment');
