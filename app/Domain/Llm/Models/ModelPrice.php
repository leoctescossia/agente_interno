<?php

namespace App\Domain\Llm\Models;

use App\Domain\Support\DomainModel;
use Illuminate\Support\Carbon;

/**
 * Preço por modelo com vigência (global). Valores em micro-USD por milhão de tokens.
 *
 * @property string $model
 * @property int $input_per_mtok_micros
 * @property int $cached_input_per_mtok_micros
 * @property int $output_per_mtok_micros
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 */
class ModelPrice extends DomainModel
{
    protected $fillable = ['model', 'input_per_mtok_micros', 'cached_input_per_mtok_micros', 'output_per_mtok_micros', 'valid_from', 'valid_to'];

    protected function casts(): array
    {
        return ['valid_from' => 'datetime', 'valid_to' => 'datetime', 'input_per_mtok_micros' => 'integer', 'cached_input_per_mtok_micros' => 'integer', 'output_per_mtok_micros' => 'integer'];
    }
}
