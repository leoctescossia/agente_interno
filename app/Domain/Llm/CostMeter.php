<?php

namespace App\Domain\Llm;

use App\Domain\Ai\Providers\ModelPriceBook;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\Models\ModelPrice;
use Illuminate\Support\Carbon;

/**
 * Custo estimado de uma chamada, pelo preço vigente do modelo (`model_prices`) ou, na falta dele, pelo
 * preço do cadastro de modelos do painel (D-154). Null quando nenhum dos dois tem o preço.
 */
final class CostMeter
{
    public function __construct(private readonly ModelPriceBook $book) {}

    public function cost(LlmResponse $response, string $model, ?Carbon $at = null): ?int
    {
        $at ??= now();
        $price = ModelPrice::query()
            ->whereIn('model', array_unique([$response->model, $model]))
            ->where('valid_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $at))
            ->orderByDesc('valid_from')
            ->first();

        $rates = $price !== null
            ? ['input' => $price->input_per_mtok_micros, 'cached_input' => $price->cached_input_per_mtok_micros, 'output' => $price->output_per_mtok_micros]
            : $this->catalog(array_values(array_unique([$model, $response->model])));
        if ($rates === null) {
            return null;
        }

        $uncached = max(0, $response->inputTokens - $response->cachedTokens);

        // micro-USD/Mtok × tokens / 1e6 (tokens de raciocínio já estão em output_tokens)
        return (int) round(
            ($uncached * $rates['input']
            + $response->cachedTokens * $rates['cached_input']
            + $response->outputTokens * $rates['output']) / 1_000_000
        );
    }

    /**
     * @param  list<string>  $models
     * @return array{input: int, cached_input: int, output: int}|null
     */
    private function catalog(array $models): ?array
    {
        $registered = ProviderModel::query()->whereIn('model', $models)->whereNotNull('input_per_mtok_micros')->whereNotNull('output_per_mtok_micros')
            ->whereHas('connection', fn ($q) => $q->where('type', ProviderType::OpenAi))->first();
        $prices = $registered !== null
            ? ['input' => $registered->input_per_mtok_micros, 'cached_input' => $registered->cached_input_per_mtok_micros, 'output' => $registered->output_per_mtok_micros]
            : $this->book->lookup(ProviderType::OpenAi, $models[0], null);
        if (! isset($prices['input'], $prices['output'])) {
            return null;
        }

        return ['input' => $prices['input'], 'cached_input' => $prices['cached_input'] ?? $prices['input'], 'output' => $prices['output']];
    }
}
