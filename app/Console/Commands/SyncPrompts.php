<?php

namespace App\Console\Commands;

use App\Domain\Llm\Prompts\PromptRepository;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:prompts:sync')]
#[Description('Cria novas versões dos prompts do núcleo cujos arquivos (resources/prompts) mudaram')]
final class SyncPrompts extends Command
{
    public function handle(PromptRepository $prompts, TenantContext $tenants): int
    {
        foreach (PromptRepository::fileKeys() as $key) {
            $version = $tenants->runAsSystem(fn () => $prompts->syncFromFile($key));
            $this->line("$key: v{$version->version}");
        }

        return self::SUCCESS;
    }
}
