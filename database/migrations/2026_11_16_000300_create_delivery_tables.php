<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbox (deliveries), tentativas de entrega e transferências para humano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary(); // = delivery_id enviado no callback
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('turn_id')->nullable();
            $table->uuid('api_client_id')->nullable();
            $table->unsignedBigInteger('delivery_seq');
            $table->string('event', 60);
            $table->text('payload'); // encrypted:array
            // pending | delivered | failed | dead | shadow_suppressed | skipped
            $table->string('status', 20);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at', 3)->nullable();
            $table->timestampTz('delivered_at', 3)->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
            $table->unique(['conversation_id', 'delivery_seq']);
            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'turn_id'])->references(['tenant_id', 'id'])->on('turns');
            $table->foreign(['tenant_id', 'api_client_id'])->references(['tenant_id', 'id'])->on('api_clients');
            $table->index(['status', 'next_attempt_at']);
            $table->index('turn_id');
        });

        Schema::create('delivery_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('delivery_id');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('latency_ms');
            $table->text('error')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->timestampTz('created_at', 3);

            $table->foreign(['tenant_id', 'delivery_id'])->references(['tenant_id', 'id'])->on('deliveries')->cascadeOnDelete();
            $table->index('delivery_id');
        });

        Schema::create('human_handoffs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('turn_id')->nullable();
            $table->string('reason', 200)->nullable();
            $table->string('source', 20); // motor | api | painel
            $table->string('agent', 120)->nullable();
            $table->unsignedBigInteger('start_seq');
            $table->timestampTz('started_at', 3);
            $table->timestampTz('resumed_at', 3)->nullable();
            $table->string('resumed_source', 20)->nullable();
            $table->string('resume_reason', 200)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations');
            $table->foreign(['tenant_id', 'turn_id'])->references(['tenant_id', 'id'])->on('turns');
            $table->index(['conversation_id', 'resumed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('human_handoffs');
        Schema::dropIfExists('delivery_attempts');
        Schema::dropIfExists('deliveries');
    }
};
