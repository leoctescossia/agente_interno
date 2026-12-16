<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase C (docs/AGENTES.md §3 e §7): agentes configuráveis. A linha do agente é o RASCUNHO;
 * cada publicação grava uma versão imutável com a configuração completa, e as execuções usam
 * sempre a versão publicada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('key', 60); // identificador estável (grafo, menções @)
            $table->string('name', 80);
            $table->string('role', 280)->default(''); // o que o agente faz, em uma frase
            $table->string('avatar_shape', 20)->default('gota');
            $table->string('avatar_color', 9)->default('#4fbfa8');
            $table->boolean('favorite')->default(false);
            $table->text('instructions')->default('');
            $table->string('prompt_mode', 10)->default('gerado'); // gerado | manual
            $table->text('prompt')->default('');
            $table->uuid('provider_model_id')->nullable();
            $table->uuid('fallback_model_id')->nullable();
            $table->string('effort', 10)->nullable(); // low | medium | high | xhigh | max
            $table->boolean('show_reasoning')->default(true);
            $table->unsignedInteger('max_output_tokens')->default(4096);
            $table->jsonb('tools')->default('[]');
            $table->jsonb('settings')->default('{}');
            $table->uuid('published_version_id')->nullable();
            $table->boolean('prompt_outdated')->default(false); // o contexto (fluxo, vizinhos) mudou desde a geração
            $table->timestampTz('archived_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'provider_model_id'])->references(['tenant_id', 'id'])->on('provider_models');
            $table->foreign(['tenant_id', 'fallback_model_id'])->references(['tenant_id', 'id'])->on('provider_models');
            $table->unique(['tenant_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX agents_key ON agents (tenant_id, key) WHERE archived_at IS NULL');

        Schema::create('agent_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('agent_id');
            $table->unsignedInteger('version');
            $table->string('name', 80);
            $table->string('role', 280);
            $table->text('instructions');
            $table->string('prompt_mode', 10);
            $table->text('prompt');
            $table->uuid('provider_model_id');
            $table->uuid('fallback_model_id')->nullable();
            $table->string('effort', 10)->nullable();
            $table->boolean('show_reasoning');
            $table->unsignedInteger('max_output_tokens');
            $table->jsonb('tools');
            $table->jsonb('settings');
            $table->string('notes', 500)->nullable();
            $table->string('published_by', 200);
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'provider_model_id'])->references(['tenant_id', 'id'])->on('provider_models');
            $table->unique(['agent_id', 'version']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::table('agents', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'published_version_id'])->references(['tenant_id', 'id'])->on('agent_versions');
        });

        // Gerações de prompt (histórico do que a IA propôs, mesmo quando descartado).
        Schema::create('agent_prompt_generations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('agent_id');
            $table->uuid('provider_model_id');
            $table->text('instructions');
            $table->jsonb('context');
            $table->text('prompt');
            $table->uuid('llm_call_id')->nullable();
            $table->string('created_by', 200);
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->index(['agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_prompt_generations');
        Schema::table('agents', fn (Blueprint $table) => $table->dropForeign(['tenant_id', 'published_version_id']));
        Schema::dropIfExists('agent_versions');
        Schema::dropIfExists('agents');
    }
};
