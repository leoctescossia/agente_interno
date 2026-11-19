<?php

namespace App\Console\Commands;

use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('ane:user:create {email} {name} {--role=leitura : admin | operador | leitura} {--tenant=* : slug dos tenants que o usuário enxerga (admin enxerga todos)} {--pii : pode revelar dados pessoais}')]
#[Description('Cria um usuário do painel e mostra a senha inicial UMA vez')]
final class CreatePanelUser extends Command
{
    public function handle(AuditLogger $audit): int
    {
        $role = Role::tryFrom((string) $this->option('role'));
        if ($role === null) {
            $this->error('Perfil inválido (admin, operador, leitura).');

            return self::FAILURE;
        }

        $email = Str::lower((string) $this->argument('email'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || User::query()->where('email', $email)->exists()) {
            $this->error('E-mail inválido ou já cadastrado.');

            return self::FAILURE;
        }

        /** @var list<string> $slugs */
        $slugs = (array) $this->option('tenant');
        $tenants = Tenant::query()->whereIn('slug', $slugs)->get();
        if ($tenants->count() !== count(array_unique($slugs))) {
            $this->error('Tenant não encontrado: '.implode(', ', array_diff($slugs, $tenants->pluck('slug')->all())));

            return self::FAILURE;
        }

        $password = Str::password(20);
        $user = User::create([
            'name' => (string) $this->argument('name'),
            'email' => $email,
            'password' => $password,
            'role' => $role,
            'can_reveal_pii' => (bool) $this->option('pii'),
        ]);
        $user->tenants()->sync($tenants->pluck('id'));
        $audit->log(AuditLogger::USER, $user, null, ['role' => $role->value, 'tenants' => $slugs, 'pii' => $user->can_reveal_pii], 'criado pela linha de comando');

        $this->info("Usuário criado: {$user->email} ({$role->value})");
        $this->line("Senha inicial (mostrada só agora): $password");
        if (config('ane.panel.require_mfa')) {
            $this->line('No primeiro acesso o painel pede a configuração do app autenticador (2FA).');
        }

        return self::SUCCESS;
    }
}
