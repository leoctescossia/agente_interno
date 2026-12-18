<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Arquivos na base de conhecimento (D-128): a versão guarda o arquivo de origem (PDF ou imagem)
 * e como ele foi lido; o texto lido vira o conteúdo indexado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_document_versions', function (Blueprint $table) {
            $table->string('source_name', 200)->nullable();
            $table->string('source_mime', 60)->nullable();
            $table->string('source_disk', 40)->nullable();
            $table->string('source_path', 300)->nullable();
            $table->jsonb('source_meta')->nullable(); // {paginas, lidas, metodo, modelo, mascarar, custo_micros}
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_document_versions', function (Blueprint $table) {
            $table->dropColumn(['source_name', 'source_mime', 'source_disk', 'source_path', 'source_meta']);
        });
    }
};
