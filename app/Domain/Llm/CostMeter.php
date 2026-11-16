<?php

namespace App\Domain\Llm;

use App\Domain\Llm\Models\ModelPrice;
use Illuminate\Support\Carbon;

/** Custo estimado de uma chamada, pelo preço vigente do modelo. Null quando o preço não está cadastrado. */
final class CostMeter
{
    public function cost(LlmResponse $response, string $model, ?Carbon $at = null): ?int
    {
        $at ??= now();
        $price = ModelPrice::query()
            ->whereIn('model', array_unique([$response->model, $model]))
            ->where('valid_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $at))
            ->orderByDesc('valid_from')
            ->first();

        if ($price === null) {
            return null;
        }

        $uncached = max(0, $response->inputTokens - $response->cachedTokens);

        // micro-USD/Mtok × tokens / 1e6 (tokens de raciocínio já estão em output_tokens)
        return (int) round(
            ($uncached * $price->input_per_mtok_micros
            + $response->cachedTokens * $price->cached_input_per_mtok_micros
            + $response->outputTokens * $price->output_per_mtok_micros) / 1_000_000
        );
    }
}
