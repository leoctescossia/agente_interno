<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conversas, turnos, mensagens e anexos.
 *
 * Toda relação entre tabelas de domínio usa FK composta (tenant_id, x_id): o banco impede
 * que uma linha de um tenant aponte para outra de outro tenant (ARCHITECTURE §5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('api_client_id')->nullable();
            $table->string('conversation_key', 200);
            $table->string('status', 30)->default('em_andamento');
            $table->uuid('flow_version_id')->nullable();
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->unsignedBigInteger('last_delivery_seq')->default(0);
            $table->timestampTz('last_inbound_at', 3)->nullable();
            $table->timestampTz('last_outbound_at', 3)->nullable();
            $table->bigInteger('cost_total_micros')->default(0);
            $table->boolean('shadow')->default(false);
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'conversation_key']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'api_client_id'])->references(['tenant_id', 'id'])->on('api_clients');
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('turns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->string('status', 20);
            $table->unsignedBigInteger('input_from_seq');
            $table->unsignedBigInteger('input_to_seq');
            $table->timestampTz('first_message_at', 3);
            $table->timestampTz('last_message_at', 3);
            $table->timestampTz('debounce_deadline', 3);
            $table->timestampTz('not_before', 3)->nullable();
            $table->unsignedInteger('supersede_count')->default(0);
            $table->uuid('superseded_by')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->timestampTz('started_at', 3)->nullable();
            $table->timestampTz('finished_at', 3)->nullable();
            $table->uuid('flow_version_id')->nullable();
            $table->jsonb('parameters_snapshot')->nullable();
            $table->jsonb('interpretation')->nullable();
            $table->jsonb('decision')->nullable();
            $table->text('error')->nullable();
            $table->bigInteger('cost_micros')->default(0);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->boolean('shadow')->default(false);
            $table->boolean('dry_run')->default(false);
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->index(['conversation_id', 'status']);
            $table->index(['status', 'debounce_deadline']);
        });

        // No máximo um turno aberto (coletando mensagens) por conversa.
        DB::statement("CREATE UNIQUE INDEX turns_one_collecting_per_conversation ON turns (conversation_id) WHERE status = 'collecting'");

        Schema::create('messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('turn_id')->nullable();
            $table->uuid('api_client_id')->nullable();
            $table->unsignedBigInteger('seq')->nullable(); // só mensagens de entrada
            $table->unsignedSmallInteger('part')->nullable(); // ordem dentro da resposta (saída)
            $table->string('direction', 3); // in | out
            $table->string('role', 20); // cliente | atendente | ane | sistema
            $table->text('content')->nullable(); // encrypted
            $table->string('external_message_id', 128)->nullable();
            $table->string('payload_hash', 64)->nullable();
            $table->timestampTz('sent_at', 3)->nullable();
            $table->timestampTz('received_at', 3);
            $table->text('caller_context')->nullable(); // encrypted:array
            $table->string('status', 20)->nullable(); // entrada: queued | processing | answered | no_reply | failed
            $table->boolean('shadow')->default(false);
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'external_message_id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'turn_id'])->references(['tenant_id', 'id'])->on('turns');
            $table->foreign(['tenant_id', 'api_client_id'])->references(['tenant_id', 'id'])->on('api_clients');
            $table->index(['conversation_id', 'created_at']);
            $table->index('turn_id');
        });

        DB::statement("CREATE UNIQUE INDEX messages_conversation_seq ON messages (conversation_id, seq) WHERE direction = 'in'");

        Schema::create('message_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('message_id');
            $table->string('external_id', 64);
            $table->string('kind', 20);
            $table->string('declared_mime', 100)->nullable();
            $table->string('detected_mime', 100)->nullable();
            $table->string('filename')->nullable();
            $table->unsignedBigInteger('declared_size')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('storage_disk', 40)->nullable();
            $table->text('storage_path')->nullable();
            $table->text('source_url')->nullable(); // encrypted
            $table->string('source_host')->nullable();
            $table->timestampTz('source_expires_at', 3)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('problem', 40)->nullable();
            $table->timestampTz('purge_after', 3)->nullable();
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
            $table->unique(['message_id', 'external_id']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'message_id'])->references(['tenant_id', 'id'])->on('messages')->cascadeOnDelete();
            $table->index(['conversation_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_attachments');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('turns');
        Schema::dropIfExists('conversations');
    }
};
