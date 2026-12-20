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

    /**
     * Schema do tenant, se houver; senão o do núcleo, sincronizado com o arquivo (uma mudança no
     * arquivo vira nova versão no primeiro uso, em vez de ficar presa à versão gravada antes).
     */
    public function get(string $type): ExtractionSchema
    {
        $tenantId = $this->tenants->current()?->id;
        $own = $tenantId === null ? null : ExtractionSchema::query()
            ->where('tenant_id', $tenantId)->where('document_type', $type)->where('active', true)->first();
        if ($own !== null) {
            return $own;
        }
        if (is_file(resource_path("extraction/$type.json"))) {
            return $this->syncFromFile($type);
        }

        return ExtractionSchema::query()->whereNull('tenant_id')->where('document_type', $type)->where('active', true)->first()
            ?? throw new RuntimeException("Schema de extração inexistente: $type");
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
