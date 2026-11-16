<?php

namespace App\Domain\Llm\Prompts;

use App\Domain\Llm\Models\PromptVersion;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Prompts versionados (prompt_versions). Versão ativa do tenant > versão ativa do núcleo.
 * Os prompts do núcleo nascem dos arquivos resources/prompts/<chave>.md; quando o arquivo
 * muda, `ane:prompts:sync` (ou o primeiro uso) cria uma nova versão.
 */
final class PromptRepository
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function get(string $key): PromptVersion
    {
        $tenantId = $this->tenants->current()?->id;

        $prompt = PromptVersion::query()->where('key', $key)->where('active', true)
            ->where(fn ($q) => $q->whereNull('tenant_id')->when($tenantId !== null, fn ($q) => $q->orWhere('tenant_id', $tenantId)))
            ->orderByRaw('tenant_id IS NULL') // do tenant primeiro
            ->first();

        return $prompt ?? $this->syncFromFile($key);
    }

    /** Cria nova versão do núcleo se o arquivo mudou. */
    public function syncFromFile(string $key): PromptVersion
    {
        $path = resource_path("prompts/$key.md");
        if (! is_file($path)) {
            throw new RuntimeException("Prompt inexistente: $key");
        }
        $content = trim((string) file_get_contents($path));
        $sha = hash('sha256', $content);

        return DB::transaction(function () use ($key, $content, $sha): PromptVersion {
            $current = PromptVersion::query()->whereNull('tenant_id')->where('key', $key)->where('active', true)->lockForUpdate()->first();
            if ($current !== null && $current->sha256 === $sha) {
                return $current;
            }

            $version = (int) PromptVersion::query()->whereNull('tenant_id')->where('key', $key)->max('version') + 1;
            $current?->update(['active' => false]);

            return PromptVersion::create(['tenant_id' => null, 'key' => $key, 'version' => $version, 'content' => $content, 'sha256' => $sha, 'active' => true, 'source' => 'arquivo']);
        });
    }

    /** @return list<string> */
    public static function fileKeys(): array
    {
        return array_map(fn ($f) => basename($f, '.md'), glob(resource_path('prompts/*.md')) ?: []);
    }
}
