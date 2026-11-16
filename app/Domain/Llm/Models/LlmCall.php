<?php

namespace App\Domain\Llm\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * @property string|null $turn_id
 * @property string|null $conversation_id
 * @property string|null $media_analysis_id
 * @property string $slot
 * @property string $purpose
 * @property string $model
 * @property list<string> $prompt_versions
 * @property int $input_tokens
 * @property int $cached_tokens
 * @property int $output_tokens
 * @property int $reasoning_tokens
 * @property int|null $cost_micros
 * @property int $latency_ms
 * @property int $attempt
 * @property string $status
 * @property string|null $error
 */
class LlmCall extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'conversation_id', 'turn_id', 'media_analysis_id', 'slot', 'purpose', 'model', 'prompt_versions',
        'input_tokens', 'cached_tokens', 'output_tokens', 'reasoning_tokens', 'cost_micros', 'latency_ms', 'attempt', 'status', 'error', 'provider_request_id'];

    protected function casts(): array
    {
        return ['prompt_versions' => 'array', 'cost_micros' => 'integer', 'input_tokens' => 'integer', 'cached_tokens' => 'integer', 'output_tokens' => 'integer'];
    }
}
