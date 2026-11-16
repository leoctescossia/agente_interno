<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Base de conhecimento (documentos aprovados, versionados, com embeddings no pgvector) e registro de ferramentas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        $dimensions = (int) config('ane.llm.embeddings.dimensions');

        Schema::create('knowledge_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('title');
            $table->string('category', 80); // faq | playbook:objecoes | …
            $table->string('status', 20)->default('active'); // active | retired
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->index(['tenant_id', 'category']);
        });

        Schema::create('knowledge_document_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('document_id');
            $table->unsignedInteger('version');
            $table->text('content');
            $table->string('content_sha256', 64);
            // indexing | indexed | approved | retired | failed
            $table->string('status', 20);
            $table->string('embedding_model', 120)->nullable();
            $table->unsignedInteger('chunk_count')->default(0);
            $table->text('error')->nullable();
            $table->string('created_by', 120)->nullable();
            $table->string('approved_by', 120)->nullable();
            $table->timestampTz('indexed_at', 3)->nullable();
            $table->timestampTz('approved_at', 3)->nullable();
            $table->timestampTz('retired_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->unique(['document_id', 'version']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'document_id'])->references(['tenant_id', 'id'])->on('knowledge_documents');
            $table->index(['tenant_id', 'status']);
        });
        // no máximo uma versão aprovada por documento
        DB::statement("CREATE UNIQUE INDEX knowledge_one_approved ON knowledge_document_versions (document_id) WHERE status = 'approved'");

        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('document_version_id');
            $table->unsignedInteger('ordinal');
            $table->text('content');
            $table->jsonb('metadata')->default('{}');
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'document_version_id'])->references(['tenant_id', 'id'])->on('knowledge_document_versions')->cascadeOnDelete();
            $table->unique(['document_version_id', 'ordinal']);
            $table->index('tenant_id');
        });
        DB::statement("ALTER TABLE knowledge_chunks ADD COLUMN embedding vector($dimensions) NOT NULL");
        DB::statement('CREATE INDEX knowledge_chunks_embedding ON knowledge_chunks USING hnsw (embedding vector_cosine_ops)');

        Schema::create('tool_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id')->nullable();
            $table->uuid('turn_id')->nullable();
            $table->string('tool', 80);
            $table->jsonb('input');
            $table->jsonb('output')->nullable();
            $table->boolean('cache_hit')->default(false);
            $table->string('status', 20); // ok | error | limit
            $table->text('error')->nullable();
            $table->unsignedInteger('latency_ms');
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'turn_id'])->references(['tenant_id', 'id'])->on('turns');
            $table->index('turn_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_calls');
        Schema::dropIfExists('knowledge_chunks');
        Schema::dropIfExists('knowledge_document_versions');
        Schema::dropIfExists('knowledge_documents');
    }
};
