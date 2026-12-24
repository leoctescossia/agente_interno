<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Envio das adesões ao Bitrix24 (D-170): a configuração da empresa, um registro por conversa e o histórico de cada passo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bitrix_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->unique();
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('category_id')->default(0);
            $table->string('stage_id', 50)->default('');
            $table->string('source_id', 50)->default('');
            $table->string('title_prefix', 100)->default('');
            $table->unsignedInteger('responsible_id')->nullable();
            $table->jsonb('notify_user_ids')->default('[]');
            $table->timestampsTz(3);

            $table->foreign('tenant_id')->references('id')->on('tenants');
        });

        Schema::create('bitrix_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->string('status', 12); // pendente | concluido | falhou
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->boolean('contact_reused')->default(false);
            $table->unsignedBigInteger('deal_id')->nullable();
            $table->timestampTz('files_sent_at', 3)->nullable();
            $table->timestampTz('linked_at', 3)->nullable();
            $table->jsonb('notified')->default('[]');  // usuários do Bitrix já avisados
            $table->text('summary')->nullable();       // cifrado: o que foi enviado, campo a campo
            $table->jsonb('pending')->default('[]');   // o que a equipe precisa completar no card
            $table->string('error', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
            $table->unique('conversation_id'); // uma conversa gera um deal só
            $table->index(['tenant_id', 'status', 'next_attempt_at']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('bitrix_export_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('export_id');
            $table->unsignedSmallInteger('attempt');
            $table->string('step', 12);
            $table->boolean('ok');
            $table->string('detail', 500);
            $table->timestampsTz(3);

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('export_id')->references('id')->on('bitrix_exports')->cascadeOnDelete();
            $table->index(['export_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bitrix_export_events');
        Schema::dropIfExists('bitrix_exports');
        Schema::dropIfExists('bitrix_settings');
    }
};
