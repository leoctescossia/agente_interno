<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisão antes do envio (D-139): quando o supervisor troca a resposta do agente pela corrigida,
 * a resposta original (que não chegou ao cliente) fica guardada na revisão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supervision_reviews', function (Blueprint $table) {
            $table->jsonb('original_reply')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('supervision_reviews', fn (Blueprint $table) => $table->dropColumn('original_reply'));
    }
};
