<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agentes de supervisão (D-120): supervisores e gerentes revisam os turnos dos agentes de
 * atendimento, deixam retornos (broncas, sugestões, elogios) que entram no contexto dos agentes
 * e, se configurado, mandam ao cliente a correção de uma informação errada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('kind', 20)->default('atendimento'); // atendimento | supervisao
        });

        Schema::create('supervision_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('supervisor_id');
            $table->uuid('supervisor_version_id');
            $table->uuid('conversation_id');
            $table->uuid('turn_id');
            $table->uuid('execution_id');
            $table->string('status', 12); // ok | falhou
            $table->string('verdict', 12)->nullable(); // ok | ajustar | grave
            $table->unsignedSmallInteger('score')->nullable(); // 0..10
            $table->text('summary')->nullable();
            $table->jsonb('correction')->nullable(); // mensagens ao cliente
            $table->string('correction_status', 12)->default('nenhuma'); // nenhuma | enviada | desligada | atrasada
            $table->string('model_label', 200)->nullable();
            $table->unsignedBigInteger('cost_micros')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'supervisor_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'execution_id'])->references(['tenant_id', 'id'])->on('executions');
            $table->unique(['tenant_id', 'id']);
            $table->unique(['supervisor_id', 'execution_id']);
            $table->index(['tenant_id', 'created_at']);
            $table->index('execution_id');
        });

        Schema::create('agent_feedbacks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('agent_id'); // quem recebe
            $table->uuid('from_agent_id'); // quem deu (supervisor)
            $table->uuid('review_id')->nullable();
            $table->string('kind', 12); // bronca | sugestao | elogio
            $table->text('text');
            $table->boolean('active')->default(true); // entra no contexto do agente
            $table->string('archived_by', 200)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'from_agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'review_id'])->references(['tenant_id', 'id'])->on('supervision_reviews');
            $table->index(['agent_id', 'active', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_feedbacks');
        Schema::dropIfExists('supervision_reviews');
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
