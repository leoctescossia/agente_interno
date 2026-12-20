<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Equipes (D-146 a D-149): pesquisa de satisfação (CSAT), reuniões das equipes com falas e ata, e metas
 * cobradas na reunião seguinte. Uma equipe é um supervisor e os agentes que ele supervisiona.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satisfaction_surveys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('agent_id')->nullable(); // quem conduziu o atendimento avaliado
            $table->uuid('asked_turn_id');
            $table->uuid('answer_turn_id')->nullable();
            $table->unsignedTinyInteger('score')->nullable(); // 1 a 5
            $table->timestampTz('asked_at', 3);
            $table->timestampTz('answered_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->index(['conversation_id', 'asked_at']);
            $table->index(['tenant_id', 'answered_at']);
        });

        Schema::create('team_meetings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('supervisor_id'); // a equipe
            $table->uuid('manager_id')->nullable();
            $table->uuid('lead_agent_id'); // quem conduz
            $table->string('kind', 12); // diaria | checkpoint | fechamento | semanal | avulsa
            $table->string('status', 16); // em_andamento | concluida | sem_atividade | perdida | falhou
            $table->timestampTz('scheduled_for', 3);
            $table->timestampTz('started_at', 3)->nullable();
            $table->timestampTz('finished_at', 3)->nullable(); // quando a última fala termina na tela
            $table->timestampTz('period_start', 3);
            $table->timestampTz('period_end', 3);
            $table->jsonb('participants'); // ids dos agentes
            $table->text('request')->nullable(); // pauta pedida por uma pessoa (avulsa)
            $table->string('requested_by', 200)->nullable();
            $table->jsonb('metrics')->nullable(); // fotografia dos índices usados na reunião
            $table->text('minutes')->nullable(); // ata em markdown
            $table->string('model_label', 200)->nullable();
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->text('error')->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'supervisor_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'lead_agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->unique(['tenant_id', 'id']);
            $table->unique(['supervisor_id', 'kind', 'scheduled_for']);
            $table->index(['tenant_id', 'scheduled_for']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('team_meeting_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('meeting_id');
            $table->unsignedSmallInteger('seq');
            $table->string('kind', 16); // numeros | cobranca | fala | elogio | bronca | combinado | meta | proposta | ajuste | sistema
            $table->uuid('agent_id')->nullable(); // quem fala; nulo = o sistema
            $table->uuid('to_agent_id')->nullable();
            $table->string('topic', 20)->nullable(); // assunto da fala
            $table->text('text');
            $table->uuid('ref_id')->nullable(); // meta, proposta ou retorno criado
            $table->timestampTz('said_at', 3); // quando aparece na tela
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'meeting_id'])->references(['tenant_id', 'id'])->on('team_meetings')->cascadeOnDelete();
            $table->unique(['meeting_id', 'seq']);
        });

        Schema::create('team_goals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('meeting_id');
            $table->uuid('agent_id');
            $table->uuid('set_by_agent_id');
            $table->string('metric', 20);
            $table->float('target');
            $table->float('baseline')->nullable(); // como estava quando a meta foi definida
            $table->text('reason')->nullable();
            $table->string('status', 14)->default('aberta'); // aberta | atingida | nao_atingida | sem_dados | substituida
            $table->float('result')->nullable();
            $table->unsignedInteger('sample')->nullable();
            $table->timestampTz('starts_at', 3);
            $table->timestampTz('ends_at', 3);
            $table->timestampTz('evaluated_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'meeting_id'])->references(['tenant_id', 'id'])->on('team_meetings')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->index(['agent_id', 'status', 'ends_at']);
        });

        // O que saiu de uma reunião aponta para ela.
        Schema::table('agent_feedbacks', fn (Blueprint $table) => $table->uuid('meeting_id')->nullable()->index());
        Schema::table('management_proposals', fn (Blueprint $table) => $table->uuid('meeting_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('management_proposals', fn (Blueprint $table) => $table->dropColumn('meeting_id'));
        Schema::table('agent_feedbacks', fn (Blueprint $table) => $table->dropColumn('meeting_id'));
        Schema::dropIfExists('team_goals');
        Schema::dropIfExists('team_meeting_entries');
        Schema::dropIfExists('team_meetings');
        Schema::dropIfExists('satisfaction_surveys');
    }
};
