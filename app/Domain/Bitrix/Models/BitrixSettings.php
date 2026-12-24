<?php

namespace App\Domain\Bitrix\Models;

use App\Domain\Bitrix\BitrixWebhook;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * Configuração do Bitrix24 de uma empresa (D-170). O webhook fica só no .env (ANE_BITRIX_WEBHOOK_URL).
 *
 * @property string $id
 * @property string $tenant_id
 * @property bool $enabled
 * @property int $category_id pipeline
 * @property string $stage_id
 * @property string $source_id
 * @property string $title_prefix
 * @property int|null $responsible_id
 * @property list<int> $notify_user_ids
 */
class BitrixSettings extends DomainModel
{
    use BelongsToTenant;

    protected $table = 'bitrix_settings';

    protected $fillable = ['tenant_id', 'enabled', 'category_id', 'stage_id', 'source_id', 'title_prefix', 'responsible_id', 'notify_user_ids'];

    protected $attributes = ['enabled' => false, 'category_id' => 0, 'stage_id' => '', 'source_id' => '', 'title_prefix' => '', 'responsible_id' => null, 'notify_user_ids' => '[]'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'category_id' => 'integer', 'responsible_id' => 'integer', 'notify_user_ids' => 'array'];
    }

    public function ready(): bool
    {
        return $this->enabled && BitrixWebhook::url() !== null;
    }

    public function dealUrl(int $dealId): ?string
    {
        $host = BitrixWebhook::host();

        return $host !== null ? "https://$host/crm/deal/details/$dealId/" : null;
    }
}
