<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fluxos criados por um gerente (D-124): ele edita o rascunho; ativar espera aprovação. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->uuid('managed_by_agent_id')->nullable();
            $table->foreign(['tenant_id', 'managed_by_agent_id'])->references(['tenant_id', 'id'])->on('agents');
        });
    }

    public function down(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'managed_by_agent_id']);
            $table->dropColumn('managed_by_agent_id');
        });
    }
};
