<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestão (D-121): gerentes acima dos supervisores. Escrevem relatórios da operação (periódicos ou
 * quando um erro se repete) e propõem mudanças no sistema (prompt, modelo, base de conhecimento,
 * parâmetros e fluxo), que só valem depois da aprovação de uma pessoa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('management_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('manager_id');
            $table->uuid('manager_version_id');
            $table->string('trigger', 20); // diario | semanal | repeticao | manual
            $table->uuid('focus_agent_id')->nullable(); // repetição: o agente que motivou
            $table->timestampTz('period_start', 3);
            $table->timestampTz('period_end', 3);
            $table->string('status', 12); // ok | falhou
            $table->text('content')->nullable(); // relatório em markdown
            $table->jsonb('stats')->nullable();
            $table->string('model_label', 200)->nullable();
            $table->unsignedBigInteger('cost_micros')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'manager_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['manager_id', 'trigger', 'created_at']);
        });

        Schema::create('management_proposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('manager_id');
            $table->uuid('report_id')->nullable();
            $table->string('kind', 20); // prompt | modelo | conhecimento | parametro | fluxo
            $table->uuid('target_agent_id')->nullable();
            $table->string('title', 200);
            $table->text('rationale');
            $table->jsonb('payload'); // a mudança proposta
            $table->jsonb('before')->nullable(); // como estava, para o diff e para detectar mudança no meio
            $table->string('status', 12)->default('pendente'); // pendente | aplicada | aceita | recusada | obsoleta
            $table->string('decided_by', 200)->nullable();
            $table->timestampTz('decided_at', 3)->nullable();
            $table->text('decision_note')->nullable();
            $table->jsonb('result')->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'manager_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'target_agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'report_id'])->references(['tenant_id', 'id'])->on('management_reports');
            $table->index(['tenant_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('management_proposals');
        Schema::dropIfExists('management_reports');
    }
};
