<?php

namespace App\Domain\Media\Vision;

use App\Domain\Media\Models\ExtractionSchema;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Schemas de extração por tipo (extraction_schemas): do tenant, ou do núcleo (resources/extraction). */
final class ExtractionSchemaRepository
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function get(string $type): ExtractionSchema
    {
        $tenantId = $this->tenants->current()?->id;

        return ExtractionSchema::query()->where('document_type', $type)->where('active', true)
            ->where(fn ($q) => $q->whereNull('tenant_id')->when($tenantId !== null, fn ($q) => $q->orWhere('tenant_id', $tenantId)))
            ->orderByRaw('tenant_id IS NULL')
            ->first() ?? $this->syncFromFile($type);
    }

    public function syncFromFile(string $type): ExtractionSchema
    {
        $path = resource_path("extraction/$type.json");
        $definition = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($definition)) {
            throw new RuntimeException("Schema de extração inexistente: $type");
        }
        $sha = hash('sha256', (string) json_encode($definition));

        return DB::transaction(function () use ($type, $definition, $sha): ExtractionSchema {
            $current = ExtractionSchema::query()->whereNull('tenant_id')->where('document_type', $type)->where('active', true)->lockForUpdate()->first();
            if ($current !== null && $current->sha256 === $sha) {
                return $current;
            }
            $version = (int) ExtractionSchema::query()->whereNull('tenant_id')->where('document_type', $type)->max('version') + 1;
            $current?->update(['active' => false]);

            return ExtractionSchema::create(['tenant_id' => null, 'document_type' => $type, 'version' => $version, 'definition' => $definition, 'sha256' => $sha, 'active' => true]);
        });
    }
}
