<?php

use App\Http\Controllers\App\AgentController;
use App\Http\Controllers\App\AuthController;
use App\Http\Controllers\App\ExecutionController;
use App\Http\Controllers\App\PanelController;
use App\Http\Controllers\App\ProviderController;
use App\Http\Controllers\App\TwoFactorController;
use App\Http\Controllers\App\WorkflowController;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Http\Middleware\EnsurePanelAdmin;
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

            // Agentes (fase C). Leitura para todos; edição só admin (checado no controller).
            Route::get('/agentes', [AgentController::class, 'index'])->name('panel.agents');
            Route::post('/agentes', [AgentController::class, 'store'])->name('panel.agents.store');
            Route::get('/agentes/{agent}', [AgentController::class, 'index'])->name('panel.agents.show');
            Route::patch('/agentes/{agent}', [AgentController::class, 'update'])->name('panel.agents.update');
            Route::delete('/agentes/{agent}', [AgentController::class, 'destroy'])->name('panel.agents.destroy');
            Route::post('/agentes/{agent}/gerar-prompt', [AgentController::class, 'generate'])->name('panel.agents.generate');
            Route::post('/agentes/{agent}/publicar', [AgentController::class, 'publish'])->name('panel.agents.publish');
            Route::post('/agentes/{agent}/versoes/{version}/restaurar', [AgentController::class, 'restore'])->name('panel.agents.restore');
            Route::post('/agentes/{agent}/testar', [AgentController::class, 'test'])->middleware('throttle:30,1')->name('panel.agents.test');

            Route::get('/fluxos', [WorkflowController::class, 'index'])->name('panel.workflows');
            Route::post('/fluxos', [WorkflowController::class, 'store'])->name('panel.workflows.store');
            Route::get('/fluxos/{workflow}', [WorkflowController::class, 'show'])->name('panel.workflows.show');
            Route::put('/fluxos/{workflow}', [WorkflowController::class, 'update'])->name('panel.workflows.update');
            Route::delete('/fluxos/{workflow}', [WorkflowController::class, 'destroy'])->name('panel.workflows.destroy');
            Route::post('/fluxos/{workflow}/publicar', [WorkflowController::class, 'publish'])->name('panel.workflows.publish');
            Route::post('/fluxos/{workflow}/ativar', [WorkflowController::class, 'activate'])->name('panel.workflows.activate');
            Route::post('/fluxos/{workflow}/versoes/{version}/restaurar', [WorkflowController::class, 'restore'])->name('panel.workflows.restore');

            Route::get('/execucoes', [ExecutionController::class, 'index'])->name('panel.executions');
            Route::get('/execucoes/{execution}', [ExecutionController::class, 'index'])->name('panel.executions.show');
            Route::post('/execucoes/{execution}/reexecutar', [ExecutionController::class, 'rerun'])->middleware('throttle:20,1')->name('panel.executions.rerun');

            Route::middleware(EnsurePanelAdmin::class)->group(function (): void {
                Route::get('/provedores', [ProviderController::class, 'index'])->name('panel.providers');
                Route::post('/provedores', [ProviderController::class, 'store'])->name('panel.providers.store');
                Route::put('/provedores/{connection}', [ProviderController::class, 'update'])->name('panel.providers.update');
                Route::delete('/provedores/{connection}', [ProviderController::class, 'destroy'])->name('panel.providers.destroy');
                Route::post('/provedores/{connection}/sincronizar', [ProviderController::class, 'sync'])->name('panel.providers.sync');
                Route::post('/provedores/{connection}/modelos', [ProviderController::class, 'addModel'])->name('panel.providers.models.store');
                Route::patch('/modelos/{model}', [ProviderController::class, 'updateModel'])->name('panel.models.update');
                Route::post('/modelos/{model}/testar', [ProviderController::class, 'testModel'])->name('panel.models.test');
            });
        });
    });
});

// Pré-visualização de anexos do painel: URL assinada de 5 minutos + sessão do painel + acesso ao tenant.
Route::get('/admin-files/{tenant}/{attachment}', AttachmentPreviewController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('panel.attachment');
