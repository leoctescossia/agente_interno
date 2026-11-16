<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:tenant:create {slug : identificador curto (a-z, 0-9, -)} {name : nome da empresa}')]
#[Description('Cria um tenant')]
final class CreateTenant extends Command
{
    public function handle(): int
    {
        $slug = (string) $this->argument('slug');
        if (preg_match('/^[a-z0-9-]{2,64}$/', $slug) !== 1) {
            $this->error('slug inválido.');

            return self::FAILURE;
        }
        if (Tenant::query()->where('slug', $slug)->exists()) {
            $this->error('Já existe um tenant com esse slug.');

            return self::FAILURE;
        }

        $tenant = Tenant::create(['slug' => $slug, 'name' => (string) $this->argument('name')]);
        $this->info("Tenant criado: {$tenant->id} ({$tenant->slug})");

        return self::SUCCESS;
    }
}
