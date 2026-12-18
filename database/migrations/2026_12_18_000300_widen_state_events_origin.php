<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A origem de uma mudança de estado é a chave do agente (até 60 caracteres, ex.:
 * `mariana_atendente_senior`); com 20 o commit do turno quebrava e o turno repetia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('state_events', function (Blueprint $table) {
            $table->string('origin', 80)->change();
        });
    }

    public function down(): void
    {
        Schema::table('state_events', function (Blueprint $table) {
            $table->string('origin', 20)->change();
        });
    }
};
