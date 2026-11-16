<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Análise de mídia: uma linha por unidade analisada (imagem ou página de PDF) e schemas de extração versionados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extraction_schemas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable(); // nulo = núcleo
            $table->string('document_type', 60);
            $table->unsignedInteger('version');
            $table->jsonb('definition');
            $table->string('sha256', 64);
            $table->boolean('active')->default(true);
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
        });
        DB::statement('CREATE UNIQUE INDEX extraction_schemas_version ON extraction_schemas (tenant_id, document_type, version) NULLS NOT DISTINCT');

        Schema::create('media_analyses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('attachment_id');
            $table->unsignedSmallInteger('page')->default(1);
            $table->string('pipeline_version', 20);
            $table->string('status', 20); // analyzed | rejected
            $table->string('classification', 40)->nullable();
            $table->decimal('classification_confidence', 4, 3)->nullable();
            $table->string('document_subtype', 20)->nullable();
            $table->string('side', 20)->nullable();
            $table->text('fields')->nullable(); // encrypted:array {campo: {valor, confianca, legivel, confirmado_por_texto?}}
            $table->jsonb('validations')->default('{}');
            $table->jsonb('quality')->default('{}');
            $table->jsonb('problems')->default('[]');
            $table->jsonb('signals')->default('{}');
            $table->jsonb('stages')->default('{}');
            $table->boolean('text_layer_used')->default(false);
            $table->unsignedSmallInteger('passes')->default(0);
            $table->bigInteger('cost_micros')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->uuid('reused_from_id')->nullable();
            $table->uuid('applied_turn_id')->nullable();
            $table->timestampTz('applied_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->unique(['attachment_id', 'page']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'attachment_id'])->references(['tenant_id', 'id'])->on('message_attachments')->cascadeOnDelete();
            $table->index(['conversation_id', 'applied_at']);
        });

        Schema::table('message_attachments', function (Blueprint $table) {
            $table->uuid('duplicate_of')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('stored_at', 3)->nullable();
        });

        Schema::table('llm_calls', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'media_analysis_id'])->references(['tenant_id', 'id'])->on('media_analyses');
        });
    }

    public function down(): void
    {
        Schema::table('llm_calls', fn (Blueprint $t) => $t->dropForeign(['tenant_id', 'media_analysis_id']));
        Schema::table('message_attachments', fn (Blueprint $t) => $t->dropColumn(['duplicate_of', 'attempts', 'error', 'stored_at']));
        Schema::dropIfExists('media_analyses');
        Schema::dropIfExists('extraction_schemas');
    }
};
