<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Webhook de entrada por equipe (D-157): um endereço secreto, o fluxo que atende e o liga/desliga. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_webhooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('supervisor_id'); // a equipe
            $table->uuid('workflow_id')->nullable();
            $table->uuid('api_client_id');
            $table->boolean('enabled')->default(false);
            $table->string('token_hash', 64)->unique();
            $table->text('token'); // encrypted: o painel mostra o endereço completo
            $table->unsignedSmallInteger('wait_s');
            $table->timestampTz('last_received_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->foreign(['tenant_id'])->references(['id'])->on('tenants');
            $table->foreign(['tenant_id', 'workflow_id'])->references(['tenant_id', 'id'])->on('workflows');
            $table->foreign(['tenant_id', 'api_client_id'])->references(['tenant_id', 'id'])->on('api_clients');
            $table->unique(['tenant_id', 'supervisor_id']);
            $table->unique(['tenant_id', 'api_client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_webhooks');
    }
};
