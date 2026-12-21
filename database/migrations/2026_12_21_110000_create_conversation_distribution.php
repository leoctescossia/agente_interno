<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distribuição dos clientes entre os atendentes da equipe do webhook: a configuração fica no próprio webhook,
 * e cada conversa guarda o atendente que recebeu (fica com ele para sempre).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_webhooks', function (Blueprint $table) {
            $table->boolean('distribution_enabled')->default(false);
            $table->jsonb('distribution_paused')->default('[]');          // ids dos atendentes pausados (não recebem clientes novos)
            $table->unsignedSmallInteger('distribution_window_h')->default(24); // conversa com mensagem nessas horas conta como ocupada
        });

        Schema::create('conversation_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('team_webhook_id');
            $table->uuid('conversation_id');
            $table->uuid('agent_id');
            $table->timestampTz('assigned_at', 3);
            $table->timestampsTz(3);

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('team_webhook_id')->references('id')->on('team_webhooks')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
            $table->unique('conversation_id');                              // uma conversa tem um atendente só
            $table->index(['team_webhook_id', 'agent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_assignments');
        Schema::table('team_webhooks', function (Blueprint $table) {
            $table->dropColumn(['distribution_enabled', 'distribution_paused', 'distribution_window_h']);
        });
    }
};
