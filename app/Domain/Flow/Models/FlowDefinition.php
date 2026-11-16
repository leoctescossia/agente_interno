<?php

namespace App\Domain\Flow\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $published_version_id
 * @property-read FlowVersion|null $publishedVersion
 */
class FlowDefinition extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'published_version_id'];

    /** @return BelongsTo<FlowVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(FlowVersion::class, 'published_version_id');
    }

    /** @return HasMany<FlowVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(FlowVersion::class);
    }
}
