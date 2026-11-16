<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Memória estruturada (estado + auditoria) e motor de fluxo (definições, versões, parâmetros, templates).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_definitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name', 100);
            $table->uuid('published_version_id')->nullable();
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
        });

        Schema::create('flow_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('flow_definition_id');
            $table->unsignedInteger('number');
            $table->unsignedSmallInteger('schema_version');
            $table->text('source_yaml');
            $table->jsonb('compiled');
            $table->string('checksum', 64);
            $table->string('status', 20); // draft | published | archived
            $table->timestampTz('published_at', 3)->nullable();
            $table->string('published_by', 120)->nullable();
            $table->timestampsTz(3);

            $table->unique(['flow_definition_id', 'number']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'flow_definition_id'])->references(['tenant_id', 'id'])->on('flow_definitions');
        });

        Schema::table('flow_definitions', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'published_version_id'])->references(['tenant_id', 'id'])->on('flow_versions');
        });

        Schema::create('flow_parameters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('flow_definition_id')->nullable(); // nulo = vale para o tenant inteiro
            $table->string('key', 120);
            $table->jsonb('value');
            $table->string('description')->nullable();
            $table->string('updated_by', 120)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'flow_definition_id'])->references(['tenant_id', 'id'])->on('flow_definitions');
        });
        DB::statement('CREATE UNIQUE INDEX flow_parameters_scope_key ON flow_parameters (tenant_id, flow_definition_id, key) NULLS NOT DISTINCT');

        Schema::create('message_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('flow_definition_id')->nullable();
            $table->string('key', 120);
            $table->string('mode', 20); // exato | adaptavel
            $table->text('body');
            $table->jsonb('variables')->default('[]');
            $table->jsonb('required_snippets')->default('[]');
            $table->unsignedInteger('version');
            $table->boolean('active')->default(true);
            $table->string('updated_by', 120)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'flow_definition_id'])->references(['tenant_id', 'id'])->on('flow_definitions');
        });
        DB::statement('CREATE UNIQUE INDEX message_templates_version ON message_templates (tenant_id, flow_definition_id, key, version) NULLS NOT DISTINCT');
        DB::statement('CREATE UNIQUE INDEX message_templates_one_active ON message_templates (tenant_id, flow_definition_id, key) NULLS NOT DISTINCT WHERE active');

        Schema::create('conversation_state', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('flow_version_id')->nullable();
            $table->string('etapa', 100)->nullable(); // fora do JSON para filtros no painel (não é dado pessoal)
            $table->text('core');  // encrypted:array
            $table->text('dados'); // encrypted:array
            $table->unsignedInteger('version')->default(0);
            $table->timestampsTz(3);

            $table->unique('conversation_id');
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'flow_version_id'])->references(['tenant_id', 'id'])->on('flow_versions');
            $table->index(['tenant_id', 'etapa']);
        });

        Schema::create('state_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('turn_id')->nullable();
            $table->string('path', 200);
            $table->text('before')->nullable(); // encrypted:array
            $table->text('after')->nullable();  // encrypted:array
            $table->boolean('accepted');
            // interpretacao | documento | motor | painel | importacao | migracao
            $table->string('origin', 20);
            $table->string('reason', 200);
            $table->string('actor', 120)->nullable();
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'turn_id'])->references(['tenant_id', 'id'])->on('turns');
            $table->index(['conversation_id', 'created_at']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'flow_version_id'])->references(['tenant_id', 'id'])->on('flow_versions');
        });
        Schema::table('turns', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'flow_version_id'])->references(['tenant_id', 'id'])->on('flow_versions');
        });
    }

    public function down(): void
    {
        Schema::table('turns', fn (Blueprint $t) => $t->dropForeign(['tenant_id', 'flow_version_id']));
        Schema::table('conversations', fn (Blueprint $t) => $t->dropForeign(['tenant_id', 'flow_version_id']));
        Schema::dropIfExists('state_events');
        Schema::dropIfExists('conversation_state');
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('flow_parameters');
        Schema::table('flow_definitions', fn (Blueprint $t) => $t->dropForeign(['tenant_id', 'published_version_id']));
        Schema::dropIfExists('flow_versions');
        Schema::dropIfExists('flow_definitions');
    }
};
