<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Follow-up de leads: configuração no webhook da equipe, canal do cliente na conversa e o histórico de contatos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('wa_phone_number_id', 30)->nullable(); // número da empresa na Meta
            $table->string('wa_contact', 20)->nullable();         // telefone do cliente
            $table->boolean('ai_enabled')->default(true);         // false: uma pessoa assumiu no sistema de chats
        });

        Schema::table('team_webhooks', function (Blueprint $table) {
            $table->jsonb('follow_up')->nullable();
        });

        Schema::create('follow_ups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('team_webhook_id');
            $table->uuid('conversation_id');
            $table->uuid('agent_id');
            $table->string('status', 10); // ativo | concluido | parado
            $table->unsignedSmallInteger('step')->default(0); // contatos já usados
            $table->unsignedSmallInteger('sent')->default(0); // contatos que de fato saíram
            $table->timestampTz('last_contact_at', 3)->nullable();
            $table->string('note', 500)->nullable(); // por que está parado ou esperando
            $table->text('history')->nullable(); // cifrado
            $table->timestampsTz(3);

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('team_webhook_id')->references('id')->on('team_webhooks')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
            $table->unique('conversation_id');
            $table->index(['team_webhook_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_ups');
        Schema::table('team_webhooks', fn (Blueprint $t) => $t->dropColumn('follow_up'));
        Schema::table('conversations', fn (Blueprint $t) => $t->dropColumn(['wa_phone_number_id', 'wa_contact', 'ai_enabled']));
    }
};
