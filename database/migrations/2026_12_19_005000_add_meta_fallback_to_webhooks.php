<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Link reserva do arquivo (o original da Meta) e o token que o abre, por equipe (D-157). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_webhooks', fn (Blueprint $table) => $table->text('meta_token')->nullable()); // encrypted
        Schema::table('message_attachments', fn (Blueprint $table) => $table->text('fallback_url')->nullable()); // encrypted
    }

    public function down(): void
    {
        Schema::table('message_attachments', fn (Blueprint $table) => $table->dropColumn('fallback_url'));
        Schema::table('team_webhooks', fn (Blueprint $table) => $table->dropColumn('meta_token'));
    }
};
