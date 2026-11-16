<?php

namespace App\Domain\Media\Models;

use App\Domain\Support\DomainModel;

/**
 * Lista de campos extraíveis por tipo de documento (extensível sem código). tenant_id nulo = núcleo.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $document_type
 * @property int $version
 * @property array{campos: array<string, array{descricao: string, tipo?: string}>} $definition
 * @property string $sha256
 * @property bool $active
 */
class ExtractionSchema extends DomainModel
{
    protected $fillable = ['tenant_id', 'document_type', 'version', 'definition', 'sha256', 'active'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'version' => 'integer', 'active' => 'boolean'];
    }
}
