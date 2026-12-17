<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Assistente do painel (D-125): chat em que a pessoa pede mudanças no sistema e um agente as faz nos
 * rascunhos (agentes, fluxos). Publicar e ativar ficam como ações que a pessoa confirma no chat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_threads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->unsignedBigInteger('user_id');
            $table->string('title', 120);
            $table->uuid('provider_model_id')->nullable();
            $table->string('status', 12)->default('livre'); // livre | trabalhando | falhou
            $table->text('error')->nullable();
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->timestampsTz(3);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'updated_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('thread_id');
            $table->string('role', 12); // user | assistant | tool | evento
            $table->text('text')->nullable();
            $table->jsonb('tool_calls')->nullable(); // [{id, name, arguments}] (assistant)
            $table->string('tool_call_id', 120)->nullable(); // (tool)
            $table->string('tool_name', 60)->nullable();
            $table->boolean('is_error')->default(false);
            $table->jsonb('action')->nullable(); // ação a confirmar: {tipo, alvo, rotulo, resumo, status, resultado}
            $table->unsignedBigInteger('cost_micros')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'thread_id'])->references(['tenant_id', 'id'])->on('assistant_threads')->cascadeOnDelete();
            $table->index(['thread_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_threads');
    }
};
