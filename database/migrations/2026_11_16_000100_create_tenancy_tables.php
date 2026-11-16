<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 64)->unique();
            $table->string('name');
            $table->jsonb('settings')->default('{}');
            $table->string('status', 20)->default('active');
            $table->timestampsTz(3);
        });

        Schema::create('api_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name');
            $table->string('key_prefix', 32)->unique();
            $table->string('key_hash', 64);
            $table->text('callback_url')->nullable();
            $table->text('callback_secrets')->nullable(); // encrypted:array
            $table->jsonb('scopes')->default('[]');
            $table->unsignedInteger('rate_limit_per_minute')->nullable();
            $table->timestampTz('revoked_at', 3)->nullable();
            $table->timestampTz('last_used_at', 3)->nullable();
            $table->timestampsTz(3);

            $table->unique(['tenant_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_clients');
        Schema::dropIfExists('tenants');
    }
};
