<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pastas (com subpastas) e etiquetas na base de conhecimento (D-130). Pastas organizam o painel;
 * etiquetas também filtram a busca dos agentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_folders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('parent_id')->nullable();
            $table->string('name', 120);
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'parent_id'])->references(['tenant_id', 'id'])->on('knowledge_folders');
            $table->index(['tenant_id', 'parent_id']);
        });

        Schema::table('knowledge_documents', function (Blueprint $table) {
            $table->uuid('folder_id')->nullable();
            $table->jsonb('tags')->default('[]');
            $table->foreign(['tenant_id', 'folder_id'])->references(['tenant_id', 'id'])->on('knowledge_folders');
            $table->index(['tenant_id', 'folder_id']);
        });
        DB::statement('CREATE INDEX knowledge_documents_tags ON knowledge_documents USING gin (tags)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS knowledge_documents_tags');
        Schema::table('knowledge_documents', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'folder_id']);
            $table->dropColumn(['folder_id', 'tags']);
        });
        Schema::dropIfExists('knowledge_folders');
    }
};
