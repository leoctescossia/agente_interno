<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes do supervisor no prompt do atendente (D-138): troca de um trecho, publicada sozinha quando
 * o mesmo problema se repete em outra conversa e as travas deixam. Recusas também ficam registradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supervision_prompt_edits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('agent_id'); // atendente ajustado
            $table->uuid('supervisor_id');
            $table->uuid('review_id')->nullable();
            $table->uuid('feedback_id')->nullable(); // retorno que pediu o ajuste
            $table->uuid('repeated_feedback_id')->nullable(); // retorno anterior, de outra conversa
            $table->string('status', 12); // aplicado | recusado | desfeito
            $table->text('reason')->nullable(); // motivo da recusa
            $table->text('before_text');
            $table->text('after_text');
            $table->uuid('from_version_id')->nullable();
            $table->uuid('to_version_id')->nullable();
            $table->string('reverted_by', 200)->nullable();
            $table->timestampTz('reverted_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign(['tenant_id', 'supervisor_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->index(['agent_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supervision_prompt_edits');
    }
};
