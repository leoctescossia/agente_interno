<?php

namespace App\Domain\Media\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Resultado da análise de uma unidade (imagem ou página de PDF).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property string $attachment_id
 * @property int $page
 * @property string $pipeline_version
 * @property string $status
 * @property string|null $classification
 * @property float|null $classification_confidence
 * @property string|null $document_subtype
 * @property string|null $side
 * @property array<string, array<string, mixed>>|null $fields
 * @property array<string, mixed> $validations
 * @property array<string, mixed> $quality
 * @property list<string> $problems
 * @property array<string, mixed> $signals
 * @property array<string, mixed> $stages
 * @property bool $text_layer_used
 * @property int $passes
 * @property int $cost_micros
 * @property int|null $duration_ms
 * @property string|null $reused_from_id
 * @property string|null $applied_turn_id
 * @property Carbon|null $applied_at
 * @property Carbon $created_at
 */
class MediaAnalysis extends DomainModel
{
    use BelongsToTenant;

    public const ANALYZED = 'analyzed';

    public const REJECTED = 'rejected';

    protected $fillable = ['tenant_id', 'conversation_id', 'attachment_id', 'page', 'pipeline_version', 'status', 'classification',
        'classification_confidence', 'document_subtype', 'side', 'fields', 'validations', 'quality', 'problems', 'signals', 'stages',
        'text_layer_used', 'passes', 'cost_micros', 'duration_ms', 'reused_from_id', 'applied_turn_id', 'applied_at'];

    protected $attributes = ['validations' => '{}', 'quality' => '{}', 'problems' => '[]', 'signals' => '{}', 'stages' => '{}'];

    protected function casts(): array
    {
        return [
            'fields' => 'encrypted:array',
            'validations' => 'array',
            'quality' => 'array',
            'problems' => 'array',
            'signals' => 'array',
            'stages' => 'array',
            'classification_confidence' => 'float',
            'text_layer_used' => 'boolean',
            'page' => 'integer',
            'passes' => 'integer',
            'cost_micros' => 'integer',
            'applied_at' => 'datetime',
        ];
    }
}
