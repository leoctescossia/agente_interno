<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\CrossTenantWrite;
use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Isolamento por tenant: escopo global em leituras e tenant_id obrigatório (e coerente) em escritas.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);
            $current = $context->current();

            if ($model->getAttribute('tenant_id') === null) {
                if ($current === null) {
                    throw new MissingTenantContext('Criação de '.$model->getTable().' sem tenant definido.');
                }
                $model->setAttribute('tenant_id', $current->id);

                return;
            }

            if ($current !== null && ! $context->isSystem() && $model->getAttribute('tenant_id') !== $current->id) {
                throw new CrossTenantWrite('Tentativa de gravar '.$model->getTable().' em outro tenant.');
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('tenant_id')) {
                throw new CrossTenantWrite('tenant_id é imutável.');
            }
        });
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
