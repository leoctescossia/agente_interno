<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Aviso de delírio com os casos, a análise da causa e as correções à espera de aprovação (D-152). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_alerts', function (Blueprint $table) {
            $table->jsonb('review_ids')->nullable(); // revisões em que o agente delirou, da mais antiga à mais nova
            $table->string('analysis_status', 12)->nullable(); // analisando | pronta | falhou
            $table->jsonb('analysis')->nullable(); // diagnóstico, causa e a explicação de cada caso
            $table->timestampTz('analysis_at', 3)->nullable(); // quando a análise foi pedida
            $table->string('model_label', 200)->nullable();
            $table->unsignedBigInteger('cost_micros')->nullable();
        });
        Schema::table('management_proposals', fn (Blueprint $table) => $table->uuid('alert_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('management_proposals', fn (Blueprint $table) => $table->dropColumn('alert_id'));
        Schema::table('agent_alerts', fn (Blueprint $table) => $table->dropColumn(['review_ids', 'analysis_status', 'analysis', 'analysis_at', 'model_label', 'cost_micros']));
    }
};
