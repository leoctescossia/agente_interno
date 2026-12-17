<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supervisão das conversas de teste da aba Conversa do agente, no modo local (D-127): a revisão
 * aponta para a conversa de teste e a mensagem revisada, em vez de conversa, turno e execução.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supervision_reviews', function (Blueprint $table) {
            $table->uuid('conversation_id')->nullable()->change();
            $table->uuid('turn_id')->nullable()->change();
            $table->uuid('execution_id')->nullable()->change();
            $table->uuid('test_chat_id')->nullable();
            $table->uuid('test_agent_id')->nullable();
            $table->string('test_message_id', 40)->nullable();
            $table->unique(['supervisor_id', 'test_chat_id', 'test_message_id']);
            $table->index('test_chat_id');
        });
    }

    public function down(): void
    {
        Schema::table('supervision_reviews', function (Blueprint $table) {
            $table->dropUnique(['supervisor_id', 'test_chat_id', 'test_message_id']);
            $table->dropIndex(['test_chat_id']);
            $table->dropColumn(['test_chat_id', 'test_agent_id', 'test_message_id']);
        });
    }
};
