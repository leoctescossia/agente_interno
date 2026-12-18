<?php

use App\Http\Controllers\App\AgentController;
use App\Http\Controllers\App\AssistantController;
use App\Http\Controllers\App\AuditController;
use App\Http\Controllers\App\AuthController;
use App\Http\Controllers\App\ConversationController;
use App\Http\Controllers\App\CostController;
use App\Http\Controllers\App\DeliveryController;
use App\Http\Controllers\App\ExecutionController;
use App\Http\Controllers\App\KnowledgeController;
use App\Http\Controllers\App\ManagementController;
use App\Http\Controllers\App\PanelController;
use App\Http\Controllers\App\ProviderController;
use App\Http\Controllers\App\SettingsController;
use App\Http\Controllers\App\SimulatorController;
use App\Http\Controllers\App\SupervisionController;
use App\Http\Controllers\App\TwoFactorController;
use App\Http\Controllers\App\UserController;
use App\Http\Controllers\App\WorkflowController;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Http\Middleware\EnsurePanelAdmin;
use App\Http\Middleware\EnsurePanelUser;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetAppTenant;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('panel.home'));
Route::redirect('/admin', '/painel');

// Painel React (docs/AGENTES.md §10). O painel antigo (/admin) foi removido na fase F.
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
            Route::post('/agentes/{agent}/testar/parar', [AgentController::class, 'stopTest'])->name('panel.agents.test.stop');
            Route::post('/agentes/{agent}/testes-fluxo/{key}/parar', [AgentController::class, 'stopFlowTest'])->name('panel.agents.flow-test.stop');
            Route::post('/agentes/{agent}/testes-fluxo', [AgentController::class, 'flowTest'])->middleware('throttle:30,1')->name('panel.agents.flow-test');
            Route::get('/agentes/{agent}/testes-fluxo/{key?}', [AgentController::class, 'flowTestState'])->name('panel.agents.flow-test.state');
            Route::get('/agentes/{agent}/testes/{chat?}', [AgentController::class, 'testChats'])->name('panel.agents.test-chats');
            Route::delete('/agentes/{agent}/testes/{chat}', [AgentController::class, 'deleteTestChat'])->name('panel.agents.test-chats.delete');
            Route::get('/agentes/{agent}/testes/{chat}/anexos/{message}/{page}', [AgentController::class, 'testAttachment'])->whereNumber(['message', 'page'])->name('panel.agents.test-chats.attachment');
            Route::post('/agentes/{agent}/relatorio', [AgentController::class, 'report'])->middleware('throttle:10,1')->name('panel.agents.report');
            Route::post('/agentes/{agent}/retornos/{feedback}/alternar', [AgentController::class, 'toggleFeedback'])->name('panel.agents.feedback.toggle');

            Route::get('/supervisao', [SupervisionController::class, 'index'])->name('panel.supervision');
            Route::get('/gestao', [ManagementController::class, 'index'])->name('panel.management');
            Route::get('/assistente/{thread?}', [AssistantController::class, 'index'])->name('panel.assistant');
            Route::post('/assistente', [AssistantController::class, 'send'])->middleware('throttle:30,1')->name('panel.assistant.send');
            Route::get('/assistente/{thread}/estado', [AssistantController::class, 'show'])->name('panel.assistant.state');
            Route::delete('/assistente/{thread}', [AssistantController::class, 'destroy'])->name('panel.assistant.destroy');
            Route::post('/assistente/acoes/{message}/{decision}', [AssistantController::class, 'decide'])->name('panel.assistant.decide');
            Route::post('/gestao/propostas/{proposal}/aprovar', [ManagementController::class, 'approve'])->name('panel.management.approve');
            Route::post('/gestao/propostas/{proposal}/recusar', [ManagementController::class, 'reject'])->name('panel.management.reject');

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

            Route::get('/conversas', [ConversationController::class, 'index'])->name('panel.conversations');
            Route::get('/conversas/{conversation}', [ConversationController::class, 'show'])->name('panel.conversations.show');
            Route::post('/conversas/{conversation}/revelar', [ConversationController::class, 'reveal'])->middleware('throttle:20,1')->name('panel.conversations.reveal');
            Route::post('/conversas/{conversation}/estado', [ConversationController::class, 'editState'])->name('panel.conversations.state');
            Route::post('/conversas/{conversation}/turnos/{turn}/dry-run', [ConversationController::class, 'dryRun'])->middleware('throttle:20,1')->name('panel.conversations.dry-run');

            Route::get('/entregas', [DeliveryController::class, 'index'])->name('panel.deliveries');
            Route::post('/entregas/{delivery}/reenviar', [DeliveryController::class, 'redeliver'])->name('panel.deliveries.redeliver');

            Route::get('/conhecimento', [KnowledgeController::class, 'index'])->name('panel.knowledge');
            Route::get('/conhecimento/{document}', [KnowledgeController::class, 'index'])->name('panel.knowledge.show');
            Route::post('/conhecimento', [KnowledgeController::class, 'store'])->name('panel.knowledge.store');
            Route::post('/conhecimento/lote', [KnowledgeController::class, 'storeBatchFile'])->middleware('throttle:120,1')->name('panel.knowledge.batch');
            Route::post('/conhecimento/pastas', [KnowledgeController::class, 'storeFolder'])->name('panel.knowledge.folders.store');
            Route::put('/conhecimento/pastas/{folder}', [KnowledgeController::class, 'updateFolder'])->name('panel.knowledge.folders.update');
            Route::delete('/conhecimento/pastas/{folder}', [KnowledgeController::class, 'destroyFolder'])->name('panel.knowledge.folders.destroy');
            Route::put('/conhecimento/{document}/organizar', [KnowledgeController::class, 'organize'])->name('panel.knowledge.organize');
            Route::post('/conhecimento/versoes/{version}/aprovar', [KnowledgeController::class, 'approve'])->name('panel.knowledge.approve');
            Route::post('/conhecimento/versoes/{version}/aposentar', [KnowledgeController::class, 'retire'])->name('panel.knowledge.retire');
            Route::get('/conhecimento/versoes/{version}/arquivo', [KnowledgeController::class, 'file'])->name('panel.knowledge.file');

            Route::get('/simulador', [SimulatorController::class, 'show'])->name('panel.simulator');
            Route::post('/simulador', [SimulatorController::class, 'send'])->middleware('throttle:60,1')->name('panel.simulator.send');
            Route::post('/simulador/nova', [SimulatorController::class, 'reset'])->name('panel.simulator.reset');

            Route::get('/custos', [CostController::class, 'index'])->name('panel.costs');

            Route::middleware(EnsurePanelAdmin::class)->group(function (): void {
                Route::get('/usuarios', [UserController::class, 'index'])->name('panel.users');
                Route::post('/usuarios', [UserController::class, 'store'])->name('panel.users.store');
                Route::put('/usuarios/{user}', [UserController::class, 'update'])->whereNumber('user')->name('panel.users.update');
                Route::get('/auditoria', [AuditController::class, 'index'])->name('panel.audit');
                Route::get('/configuracoes', [SettingsController::class, 'index'])->name('panel.settings');
                Route::put('/configuracoes', [SettingsController::class, 'update'])->name('panel.settings.update');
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
