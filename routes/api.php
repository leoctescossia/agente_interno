<?php

use App\Http\Api\V1\Controllers\ConversationController;
use App\Http\Api\V1\Controllers\HealthController;
use App\Http\Api\V1\Controllers\MessageController;
use App\Http\Api\V1\Controllers\PhoneNumberController;
use App\Http\Api\Webhook\AuthenticateWebhook;
use App\Http\Api\Webhook\WebhookController;
use Illuminate\Support\Facades\Route;

// Contrato: docs/openapi.yaml
Route::middleware('ane.request_id')->group(function () {
    Route::get('health', HealthController::class);

    // Sistema de chats, por equipe (D-157): o segredo está no endereço.
    Route::post('webhook/{token}', WebhookController::class)->where('token', '[A-Za-z0-9]{48}')->middleware([AuthenticateWebhook::class, 'ane.rate_limit'])->name('webhook.receive');

    Route::prefix('v1')->middleware(['ane.auth', 'ane.rate_limit'])->group(function () {
        Route::post('messages', [MessageController::class, 'store']);
        Route::get('messages/{id}', [MessageController::class, 'show']);

        Route::get('conversations/{key}', [ConversationController::class, 'show']);

        Route::get('phone-numbers/normalize', [PhoneNumberController::class, 'normalize']);
    });
});
