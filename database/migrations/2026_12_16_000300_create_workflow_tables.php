<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase D (docs/AGENTES.md §3, §4 e §9): fluxos em grafo e execuções.
 * O fluxo guarda o rascunho; publicar grava uma versão imutável. Um fluxo ativo por tenant atende
 * as conversas. Cada turno gera uma execução com passos e eventos (linha do tempo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name', 80);
            $table->string('description', 500)->default('');
            $table->jsonb('graph');
            $table->boolean('active')->default(false);
            $table->uuid('published_version_id')->nullable();
            $table->timestampTz('archived_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->unique(['tenant_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX workflows_one_active ON workflows (tenant_id) WHERE active');

        Schema::create('workflow_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('workflow_id');
            $table->unsignedInteger('version');
            $table->jsonb('graph');
            $table->string('notes', 500)->nullable();
            $table->string('published_by', 200);
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'workflow_id'])->references(['tenant_id', 'id'])->on('workflows');
            $table->unique(['workflow_id', 'version']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::table('workflows', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'published_version_id'])->references(['tenant_id', 'id'])->on('workflow_versions');
        });

        Schema::create('executions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('workflow_version_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->uuid('turn_id')->nullable();
            $table->string('status', 20); // running | ok | sem_resposta | falhou
            $table->boolean('dry_run')->default(false);
            $table->string('etapa', 60)->nullable();
            $table->string('final_agent_key', 60)->nullable();
            $table->unsignedInteger('steps')->default(0);
            $table->unsignedInteger('transfers')->default(0);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->jsonb('output')->nullable(); // mensagens finais e ações
            $table->text('error')->nullable();
            $table->timestampTz('started_at', 3);
            $table->timestampTz('finished_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'workflow_version_id'])->references(['tenant_id', 'id'])->on('workflow_versions');
            $table->foreign(['conversation_id'])->references(['id'])->on('conversations');
            $table->index(['tenant_id', 'started_at']);
            $table->index(['tenant_id', 'status', 'started_at']);
            $table->index(['turn_id']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('execution_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('execution_id');
            $table->unsignedInteger('seq');
            $table->string('node_id', 60);
            $table->string('node_type', 20);
            $table->string('kind', 20)->default('no'); // no | consulta | reescrita | contingencia
            $table->uuid('agent_id')->nullable();
            $table->uuid('agent_version_id')->nullable();
            $table->uuid('provider_model_id')->nullable();
            $table->string('status', 20); // ok | erro
            $table->jsonb('input')->nullable();
            $table->jsonb('output')->nullable();
            $table->text('reasoning')->nullable();
            $table->jsonb('tool_calls')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('started_at', 3);
            $table->timestampTz('finished_at', 3)->nullable();

            $table->foreign(['tenant_id', 'execution_id'])->references(['tenant_id', 'id'])->on('executions')->cascadeOnDelete();
            $table->unique(['execution_id', 'seq']);
        });

        Schema::create('execution_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('execution_id');
            $table->unsignedInteger('seq');
            $table->string('type', 30);
            $table->jsonb('payload');
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'execution_id'])->references(['tenant_id', 'id'])->on('executions')->cascadeOnDelete();
            $table->unique(['execution_id', 'seq']);
        });

        Schema::table('turns', function (Blueprint $table) {
            $table->uuid('workflow_version_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('turns', fn (Blueprint $table) => $table->dropColumn('workflow_version_id'));
        Schema::dropIfExists('execution_events');
        Schema::dropIfExists('execution_steps');
        Schema::dropIfExists('executions');
        Schema::table('workflows', fn (Blueprint $table) => $table->dropForeign(['tenant_id', 'published_version_id']));
        Schema::dropIfExists('workflow_versions');
        Schema::dropIfExists('workflows');
    }
};
