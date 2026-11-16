<?php

use App\Http\Api\V1\Controllers\ConversationController;
use App\Http\Api\V1\Controllers\HealthController;
use App\Http\Api\V1\Controllers\MessageController;
use App\Http\Api\V1\Controllers\PhoneNumberController;
use Illuminate\Support\Facades\Route;

// Contrato: docs/openapi.yaml
Route::middleware('ane.request_id')->group(function () {
    Route::get('health', HealthController::class);

    Route::prefix('v1')->middleware(['ane.auth', 'ane.rate_limit'])->group(function () {
        Route::post('messages', [MessageController::class, 'store']);
        Route::get('messages/{id}', [MessageController::class, 'show']);

        Route::get('conversations/{key}', [ConversationController::class, 'show']);
        Route::post('conversations/{key}/handoff', [ConversationController::class, 'handoff']);
        Route::post('conversations/{key}/resume', [ConversationController::class, 'resume']);

        Route::get('phone-numbers/normalize', [PhoneNumberController::class, 'normalize']);
    });
});
