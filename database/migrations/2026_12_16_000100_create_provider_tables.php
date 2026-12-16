<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase B (docs/AGENTES.md §8): conexões de provedor por tenant e catálogo de modelos com
 * capacidades e preços. As chamadas passam a registrar provedor, conexão e escrita de cache.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name', 80);
            $table->string('type', 30); // openai | anthropic | openrouter | openai_compatible
            $table->string('base_url', 300)->nullable();
            $table->text('api_key')->nullable(); // cifrada (cast encrypted)
            $table->jsonb('settings')->default('{}');
            $table->string('status', 20)->default('unchecked'); // unchecked | ok | error
            $table->timestampTz('last_checked_at', 3)->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('provider_models', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('connection_id');
            $table->string('model', 200);
            $table->string('label', 200);
            $table->boolean('enabled')->default(false);
            $table->jsonb('capabilities')->default('{}');
            $table->unsignedInteger('context_window')->nullable();
            $table->unsignedInteger('max_output_tokens')->nullable();
            // micro-USD por milhão de tokens; nulo = sem preço (custo desconhecido)
            $table->bigInteger('input_per_mtok_micros')->nullable();
            $table->bigInteger('cached_input_per_mtok_micros')->nullable();
            $table->bigInteger('cache_write_per_mtok_micros')->nullable();
            $table->bigInteger('output_per_mtok_micros')->nullable();
            $table->string('source', 20)->default('catalogo'); // catalogo | manual
            $table->boolean('customized')->default(false); // editado no painel: a sincronização não sobrescreve
            $table->boolean('available')->default(true); // ainda listado pelo provedor
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'connection_id'])->references(['tenant_id', 'id'])->on('provider_connections')->cascadeOnDelete();
            $table->unique(['connection_id', 'model']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'enabled']);
        });

        Schema::table('llm_calls', function (Blueprint $table) {
            $table->string('provider', 30)->nullable();
            $table->uuid('provider_connection_id')->nullable();
            $table->uuid('provider_model_id')->nullable();
            $table->unsignedInteger('cache_write_tokens')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('llm_calls', function (Blueprint $table) {
            $table->dropColumn(['provider', 'provider_connection_id', 'provider_model_id', 'cache_write_tokens']);
        });
        Schema::dropIfExists('provider_models');
        Schema::dropIfExists('provider_connections');
    }
};
