<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Bem-estar dos agentes (D-151): tipo de cada erro apontado na revisão e alertas abertos para a pessoa responsável. */
return new class extends Migration
{
    public function up(): void
    {
        // Lista de {agente (id), tipo}; nulo = revisão anterior à classificação, vazio = sem erro.
        Schema::table('supervision_reviews', fn (Blueprint $table) => $table->jsonb('error_types')->nullable());

        Schema::create('agent_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('agent_id');
            $table->string('kind', 12); // delirio
            $table->text('text');
            $table->uuid('review_id')->nullable(); // a revisão que disparou
            $table->timestampTz('closed_at', 3)->nullable();
            $table->string('closed_by', 200)->nullable(); // painel:… ou sistema (voltou ao normal)
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->index(['tenant_id', 'closed_at']);
        });
        // Um alerta aberto por agente e tipo, mesmo com revisões simultâneas.
        DB::statement('CREATE UNIQUE INDEX agent_alerts_open_unique ON agent_alerts (agent_id, kind) WHERE closed_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_alerts');
        Schema::table('supervision_reviews', fn (Blueprint $table) => $table->dropColumn('error_types'));
    }
};
