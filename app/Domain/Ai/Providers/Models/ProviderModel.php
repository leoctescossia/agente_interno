<?php

namespace App\Domain\Ai\Providers\Models;

use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo disponível numa conexão. Só modelos habilitados podem ser escolhidos pelos agentes.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $connection_id
 * @property string $model
 * @property string $label
 * @property bool $enabled
 * @property array<string, bool> $capabilities
 * @property int|null $context_window
 * @property int|null $max_output_tokens
 * @property int|null $input_per_mtok_micros
 * @property int|null $cached_input_per_mtok_micros
 * @property int|null $cache_write_per_mtok_micros
 * @property int|null $output_per_mtok_micros
 * @property string $source
 * @property bool $customized
 * @property bool $available
 * @property-read ProviderConnection $connection
 */
class ProviderModel extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'connection_id', 'model', 'label', 'enabled', 'capabilities', 'context_window', 'max_output_tokens',
        'input_per_mtok_micros', 'cached_input_per_mtok_micros', 'cache_write_per_mtok_micros', 'output_per_mtok_micros',
        'source', 'customized', 'available'];

    protected $attributes = ['capabilities' => '{}', 'enabled' => false, 'source' => 'catalogo', 'customized' => false, 'available' => true];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'capabilities' => 'array',
            'customized' => 'boolean',
            'available' => 'boolean',
            'context_window' => 'integer',
            'max_output_tokens' => 'integer',
            'input_per_mtok_micros' => 'integer',
            'cached_input_per_mtok_micros' => 'integer',
            'cache_write_per_mtok_micros' => 'integer',
            'output_per_mtok_micros' => 'integer',
        ];
    }

    /** @return BelongsTo<ProviderConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(ProviderConnection::class, 'connection_id');
    }

    public function caps(): Capabilities
    {
        return Capabilities::fromArray($this->capabilities);
    }

    public function hasPrice(): bool
    {
        return $this->input_per_mtok_micros !== null && $this->output_per_mtok_micros !== null;
    }

    /**
     * Custo em micro-USD. Leitura de cache sem preço próprio cobra como entrada; escrita no cache
     * sem preço próprio também. Null quando o modelo não tem preço.
     */
    public function cost(ChatUsage $usage): ?int
    {
        if (! $this->hasPrice()) {
            return null;
        }
        $input = (int) $this->input_per_mtok_micros;
        $uncached = max(0, $usage->input - $usage->cachedRead - $usage->cacheWrite);

        return (int) round((
            $uncached * $input
            + $usage->cachedRead * ($this->cached_input_per_mtok_micros ?? $input)
            + $usage->cacheWrite * ($this->cache_write_per_mtok_micros ?? $input)
            + $usage->output * (int) $this->output_per_mtok_micros
        ) / 1_000_000);
    }
}
