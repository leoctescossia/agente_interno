<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Painel (Fase 7): perfis de acesso, 2FA, acesso por tenant e auditoria das ações humanas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('leitura'); // admin | operador | leitura
            $table->boolean('can_reveal_pii')->default(false);
            $table->boolean('active')->default(true);
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
        });

        // Tenants que o usuário enxerga (admin enxerga todos).
        Schema::create('tenant_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->primary(['user_id', 'tenant_id']);
        });

        // Dry-run (§15): turno reexecutado a partir de outro, sem estado nem entrega.
        Schema::table('turns', function (Blueprint $table) {
            $table->uuid('dry_run_of')->nullable();
            $table->string('dry_run_by', 120)->nullable();
            $table->foreign(['tenant_id', 'dry_run_of'])->references(['tenant_id', 'id'])->on('turns');
        });

        // Somente inserção. before/after criptografados (podem conter dados pessoais).
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor', 120);
            $table->string('action', 40);
            $table->string('subject_type', 60)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->text('before')->nullable(); // encrypted:array
            $table->text('after')->nullable();  // encrypted:array
            $table->string('reason', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestampTz('created_at', 3);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('tenant_user');
        Schema::table('turns', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'dry_run_of']);
            $table->dropColumn(['dry_run_of', 'dry_run_by']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'can_reveal_pii', 'active', 'app_authentication_secret', 'app_authentication_recovery_codes']);
        });
    }
};
