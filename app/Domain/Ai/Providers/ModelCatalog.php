<?php

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Llm\LlmException;
use Illuminate\Support\Facades\DB;

/**
 * Sincroniza o catálogo de modelos de uma conexão. Modelos editados no painel (`customized`)
 * mantêm capacidades, limites e preços; modelos que sumiram da listagem ficam marcados como
 * indisponíveis (não são apagados: agentes podem apontar para eles).
 */
final class ModelCatalog
{
    public function __construct(private readonly DriverRegistry $drivers, private readonly ModelPriceBook $prices) {}

    /**
     * Testa a conexão listando os modelos. Grava o estado da conexão.
     *
     * @return list<ModelInfo>
     *
     * @throws LlmException
     */
    public function check(ProviderConnection $connection): array
    {
        try {
            $models = $this->drivers->for($connection->type)->models($connection);
        } catch (LlmException $e) {
            $connection->forceFill(['status' => ProviderConnection::STATUS_ERROR, 'last_error' => mb_substr($e->getMessage(), 0, 1000), 'last_checked_at' => now()])->save();

            throw $e;
        }
        $connection->forceFill(['status' => ProviderConnection::STATUS_OK, 'last_error' => null, 'last_checked_at' => now()])->save();

        return $models;
    }

    /**
     * @return array{added: int, updated: int, unavailable: int}
     *
     * @throws LlmException
     */
    public function sync(ProviderConnection $connection): array
    {
        $infos = $this->check($connection);

        return DB::transaction(function () use ($connection, $infos): array {
            /** @var array<string, ProviderModel> $existing */
            $existing = $connection->models()->get()->keyBy('model')->all();
            $added = $updated = 0;
            $seen = [];

            foreach ($infos as $info) {
                $seen[$info->id] = true;
                $model = $existing[$info->id] ?? null;
                // A listagem da OpenAI e da Anthropic não traz preço: tabela de referência (D-119).
                $prices = $info->prices !== [] ? $info->prices : $this->prices->lookup($connection->type, $info->id, $connection->tenant_id);
                $catalog = [
                    'label' => mb_substr($info->label, 0, 200),
                    'capabilities' => $info->capabilities,
                    'context_window' => $info->contextWindow,
                    'max_output_tokens' => $info->maxOutputTokens,
                    'input_per_mtok_micros' => $prices['input'] ?? null,
                    'cached_input_per_mtok_micros' => $prices['cached_input'] ?? null,
                    'cache_write_per_mtok_micros' => $prices['cache_write'] ?? null,
                    'output_per_mtok_micros' => $prices['output'] ?? null,
                ];

                if ($model === null) {
                    ProviderModel::create(['tenant_id' => $connection->tenant_id, 'connection_id' => $connection->id, 'model' => $info->id,
                        'enabled' => false, 'source' => 'catalogo', ...$catalog]);
                    $added++;

                    continue;
                }

                $model->fill(['available' => true]);
                if (! $model->customized && $model->source === 'catalogo') {
                    $model->fill($catalog);
                }
                if ($model->isDirty()) {
                    $model->save();
                    $updated++;
                }
            }

            $unavailable = 0;
            foreach ($existing as $id => $model) {
                if (! isset($seen[$id]) && $model->source === 'catalogo' && $model->available) {
                    $model->forceFill(['available' => false])->save();
                    $unavailable++;
                }
            }

            return ['added' => $added, 'updated' => $updated, 'unavailable' => $unavailable];
        });
    }
}
