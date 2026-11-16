<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Camada LLM: prompts versionados, preços com vigência, registro de chamadas e regras de saída.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prompt_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable(); // nulo = prompt do núcleo
            $table->string('key', 120);
            $table->unsignedInteger('version');
            $table->text('content');
            $table->string('sha256', 64);
            $table->boolean('active')->default(true);
            $table->string('source', 20)->default('arquivo'); // arquivo | painel
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
        });
        DB::statement('CREATE UNIQUE INDEX prompt_versions_version ON prompt_versions (tenant_id, key, version) NULLS NOT DISTINCT');
        DB::statement('CREATE UNIQUE INDEX prompt_versions_one_active ON prompt_versions (tenant_id, key) NULLS NOT DISTINCT WHERE active');

        Schema::create('model_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('model', 120);
            // micro-USD por milhão de tokens
            $table->bigInteger('input_per_mtok_micros');
            $table->bigInteger('cached_input_per_mtok_micros');
            $table->bigInteger('output_per_mtok_micros');
            $table->timestampTz('valid_from', 3);
            $table->timestampTz('valid_to', 3)->nullable();
            $table->timestampsTz(3);

            $table->index(['model', 'valid_from']);
        });

        Schema::create('llm_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id')->nullable();
            $table->uuid('turn_id')->nullable();
            $table->uuid('media_analysis_id')->nullable();
            $table->string('slot', 30);
            $table->string('purpose', 60);
            $table->string('model', 120);
            $table->jsonb('prompt_versions')->default('[]');
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('reasoning_tokens')->default(0);
            $table->bigInteger('cost_micros')->nullable(); // nulo = preço do modelo não cadastrado
            $table->unsignedInteger('latency_ms');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('status', 20); // ok | error
            $table->text('error')->nullable();
            $table->string('provider_request_id', 120)->nullable();
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'turn_id'])->references(['tenant_id', 'id'])->on('turns');
            $table->index(['tenant_id', 'created_at']);
            $table->index('turn_id');
            $table->index('conversation_id');
        });

        Schema::create('output_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('type', 30); // termo_proibido | regex_proibida
            $table->text('pattern');
            $table->string('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('output_rules');
        Schema::dropIfExists('llm_calls');
        Schema::dropIfExists('model_prices');
        Schema::dropIfExists('prompt_versions');
    }
};
