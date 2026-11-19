<?php

use App\Http\Controllers\Panel\AttachmentPreviewController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/admin'));

// Pré-visualização de anexos do painel: URL assinada de 5 minutos + sessão do painel + acesso ao tenant.
Route::get('/admin-files/{tenant}/{attachment}', AttachmentPreviewController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('panel.attachment');
