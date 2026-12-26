<?php

use App\Http\Controllers\App\AgentAlertController;
use App\Http\Controllers\App\AgentController;
use App\Http\Controllers\App\AssistantController;
use App\Http\Controllers\App\AuditController;
use App\Http\Controllers\App\AuthController;
use App\Http\Controllers\App\BitrixController;
use App\Http\Controllers\App\ClientController;
use App\Http\Controllers\App\ConversationController;
use App\Http\Controllers\App\CostController;
use App\Http\Controllers\App\DeliveryController;
use App\Http\Controllers\App\DistributionController;
use App\Http\Controllers\App\ExecutionController;
use App\Http\Controllers\App\FollowUpController;
use App\Http\Controllers\App\KnowledgeController;
use App\Http\Controllers\App\ManagementController;
use App\Http\Controllers\App\PanelController;
use App\Http\Controllers\App\ProviderController;
use App\Http\Controllers\App\SettingsController;
use App\Http\Controllers\App\SimulatorController;
use App\Http\Controllers\App\SupervisionController;
use App\Http\Controllers\App\TeamController;
use App\Http\Controllers\App\TeamWebhookController;
use App\Http\Controllers\App\TwoFactorController;
use App\Http\Controllers\App\UserController;
use App\Http\Controllers\App\WebhookHistoryController;
use App\Http\Controllers\App\WorkflowController;
use App\Http\Controllers\Panel\AttachmentPreviewController;
use App\Http\Controllers\Panel\FlowImageController;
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
            Route::patch('/agentes/{agent}/ajustes/{edit}', [AgentController::class, 'updatePromptEdit'])->name('panel.agents.prompt_edit.update');
            Route::post('/agentes/{agent}/ajustes/{edit}/desfazer', [AgentController::class, 'revertPromptEdit'])->name('panel.agents.prompt_edit.revert');

            Route::get('/supervisao', [SupervisionController::class, 'index'])->name('panel.supervision');
            Route::patch('/supervisao/revisoes/{review}', [SupervisionController::class, 'updateReview'])->name('panel.supervision.review.update');
            Route::patch('/supervisao/retornos/{feedback}', [SupervisionController::class, 'updateFeedback'])->name('panel.supervision.feedback.update');
            // Equipes (D-146 a D-149): escritório ao vivo, reuniões e desempenho.
            Route::get('/escritorio', [TeamController::class, 'office'])->name('panel.office');
            Route::get('/escritorio/estado', [TeamController::class, 'officeState'])->name('panel.office.state');
            Route::get('/reunioes', [TeamController::class, 'meetings'])->name('panel.meetings');
            Route::post('/reunioes', [TeamController::class, 'callMeeting'])->middleware('throttle:10,1')->name('panel.meetings.call');
            Route::get('/reunioes/{meeting}', [TeamController::class, 'meetings'])->name('panel.meetings.show');
            Route::get('/reunioes/{meeting}/estado', [TeamController::class, 'meetingState'])->name('panel.meetings.state');
            Route::get('/alertas', [TeamController::class, 'alerts'])->name('panel.alerts');
            Route::get('/alertas/{alert}', [AgentAlertController::class, 'show'])->whereUuid('alert')->name('panel.alerts.show');
            Route::post('/alertas/{alert}/analisar', [AgentAlertController::class, 'analyze'])->whereUuid('alert')->middleware('throttle:10,1')->name('panel.alerts.analyze');
            Route::post('/alertas/{alert}/visto', [TeamController::class, 'closeAlert'])->whereUuid('alert')->name('panel.alerts.close');
            Route::get('/desempenho', [TeamController::class, 'performance'])->name('panel.performance');

            Route::get('/gestao', [ManagementController::class, 'index'])->name('panel.management');
            Route::get('/assistente/{thread?}', [AssistantController::class, 'index'])->name('panel.assistant');
            Route::post('/assistente', [AssistantController::class, 'send'])->middleware('throttle:30,1')->name('panel.assistant.send');
            Route::get('/assistente/{thread}/estado', [AssistantController::class, 'show'])->name('panel.assistant.state');
            Route::post('/assistente/{thread}/parar', [AssistantController::class, 'stop'])->name('panel.assistant.stop');
            Route::delete('/assistente/{thread}', [AssistantController::class, 'destroy'])->name('panel.assistant.destroy');
            Route::post('/assistente/acoes/{message}/{decision}', [AssistantController::class, 'decide'])->name('panel.assistant.decide');
            Route::post('/gestao/propostas/{proposal}/aprovar', [ManagementController::class, 'approve'])->name('panel.management.approve');
            Route::post('/gestao/propostas/{proposal}/recusar', [ManagementController::class, 'reject'])->name('panel.management.reject');

            Route::get('/fluxos', [WorkflowController::class, 'index'])->name('panel.workflows');
            Route::post('/fluxos', [WorkflowController::class, 'store'])->name('panel.workflows.store');
            Route::post('/fluxos/imagens', [WorkflowController::class, 'uploadImage'])->name('panel.workflows.image');
            Route::get('/fluxos/imagens/{key}', [WorkflowController::class, 'image'])->name('panel.workflows.image.show');
            Route::get('/fluxos/{workflow}', [WorkflowController::class, 'show'])->name('panel.workflows.show');
            Route::put('/fluxos/{workflow}', [WorkflowController::class, 'update'])->name('panel.workflows.update');
            Route::delete('/fluxos/{workflow}', [WorkflowController::class, 'destroy'])->name('panel.workflows.destroy');
            Route::post('/fluxos/{workflow}/publicar', [WorkflowController::class, 'publish'])->name('panel.workflows.publish');
            Route::post('/fluxos/{workflow}/ativar', [WorkflowController::class, 'activate'])->name('panel.workflows.activate');
            Route::post('/fluxos/{workflow}/versoes/{version}/restaurar', [WorkflowController::class, 'restore'])->name('panel.workflows.restore');

            Route::get('/execucoes', [ExecutionController::class, 'index'])->name('panel.executions');
            Route::get('/execucoes/{execution}', [ExecutionController::class, 'index'])->name('panel.executions.show');
            Route::post('/execucoes/{execution}/reexecutar', [ExecutionController::class, 'rerun'])->middleware('throttle:20,1')->name('panel.executions.rerun');

            Route::get('/clientes', [ClientController::class, 'index'])->name('panel.clients');
            Route::get('/clientes/exportar', [ClientController::class, 'export'])->middleware('throttle:10,1')->name('panel.clients.export');
            Route::get('/clientes/{conversation}', [ClientController::class, 'show'])->whereUuid('conversation')->name('panel.clients.show');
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
                Route::get('/configuracoes/distribuicao', [DistributionController::class, 'index'])->name('panel.distribution');
                Route::put('/configuracoes/distribuicao/{supervisor}', [DistributionController::class, 'update'])->whereUuid('supervisor')->name('panel.distribution.update');
                Route::get('/configuracoes/follow-up', [FollowUpController::class, 'index'])->name('panel.follow-up');
                Route::put('/configuracoes/follow-up/{supervisor}', [FollowUpController::class, 'update'])->whereUuid('supervisor')->name('panel.follow-up.update');
                Route::post('/configuracoes/follow-up/agente', [FollowUpController::class, 'createAgent'])->name('panel.follow-up.agent');
                Route::get('/configuracoes/bitrix', [BitrixController::class, 'index'])->name('panel.bitrix');
                Route::put('/configuracoes/bitrix', [BitrixController::class, 'update'])->name('panel.bitrix.update');
                Route::get('/configuracoes/bitrix/historico', [BitrixController::class, 'history'])->name('panel.bitrix.history');
                Route::post('/configuracoes/bitrix/testar', [BitrixController::class, 'test'])->middleware('throttle:10,1')->name('panel.bitrix.test');
                Route::post('/configuracoes/bitrix/envios/{export}/reenviar', [BitrixController::class, 'retry'])->whereUuid('export')->middleware('throttle:20,1')->name('panel.bitrix.retry');
                Route::get('/webhooks/historico', [WebhookHistoryController::class, 'index'])->name('panel.webhooks.history');
                Route::put('/configuracoes/webhooks/{supervisor}', [TeamWebhookController::class, 'update'])->whereUuid('supervisor')->name('panel.webhooks.update');
                Route::post('/configuracoes/webhooks/{supervisor}/novo-endereco', [TeamWebhookController::class, 'rotate'])->whereUuid('supervisor')->name('panel.webhooks.rotate');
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

// Imagens que o fluxo envia ao cliente (D-143): URL assinada sem validade, sem sessão (o integrador baixa).
Route::get('/saida/{tenant}/{file}', FlowImageController::class)
    ->middleware('signed')
    ->name('flow.image');

// Pré-visualização de anexos do painel: URL assinada de 5 minutos + sessão do painel + acesso ao tenant.
Route::get('/admin-files/{tenant}/{attachment}', AttachmentPreviewController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('panel.attachment');
