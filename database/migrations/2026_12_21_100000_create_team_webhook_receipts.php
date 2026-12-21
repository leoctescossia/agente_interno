<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Histórico de tudo que cada webhook de equipe recebe: o pedido como chegou e o que foi respondido. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_webhook_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('team_webhook_id');
            $table->timestampTz('received_at', 3);
            $table->string('method', 10);
            $table->string('ip', 64)->nullable();
            $table->string('user_agent', 300)->nullable();
            $table->jsonb('headers')->nullable();
            $table->text('body')->nullable();   // JSON como chegou (cortado em ~200 KB)
            $table->unsignedInteger('body_bytes')->default(0);
            $table->boolean('body_truncated')->default(false);
            $table->string('contact', 80)->nullable();   // wa_id do cliente, para filtrar
            $table->unsignedSmallInteger('messages_count')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('result', 30)->nullable(); // respondida | processando | sem_resposta | ia_desligada | rejeitada | erro
            $table->string('error_code', 60)->nullable();
            $table->text('error_detail')->nullable();
            $table->text('response_body')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampsTz(3);

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('team_webhook_id')->references('id')->on('team_webhooks')->cascadeOnDelete();
            $table->index(['tenant_id', 'received_at']);
            $table->index(['team_webhook_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_webhook_receipts');
    }
};
