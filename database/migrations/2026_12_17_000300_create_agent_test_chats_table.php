<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Conversas de teste da aba Conversa de um agente, guardadas por pessoa do painel (D-122). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_test_chats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('agent_id');
            $table->unsignedBigInteger('user_id');
            $table->string('title', 120);
            $table->jsonb('messages'); // [{role, text, reasoning?, meta?, error?, at}]
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->timestampsTz(3);

            $table->foreign(['tenant_id', 'agent_id'])->references(['tenant_id', 'id'])->on('agents');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['agent_id', 'user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_test_chats');
    }
};
