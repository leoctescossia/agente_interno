<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Imagens do agente (ex.: exemplo de fatura) saem pela API da Meta, e o agregador é avisado para mostrá-las no chat. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_webhooks', function (Blueprint $table) {
            $table->boolean('send_images')->default(false);
            $table->string('outbound_log_url', 500)->nullable();
            $table->string('outbound_sent_by', 60)->default('ane');
        });
    }

    public function down(): void
    {
        Schema::table('team_webhooks', fn (Blueprint $table) => $table->dropColumn(['send_images', 'outbound_log_url', 'outbound_sent_by']));
    }
};
