<?php

namespace App\Domain\Bitrix\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Um passo de um envio ao Bitrix24: o que foi feito ou por que falhou.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $export_id
 * @property int $attempt
 * @property string $step contato | deal | arquivos | vinculo | aviso | envio
 * @property bool $ok
 * @property string $detail
 * @property Carbon $created_at
 */
class BitrixExportEvent extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'export_id', 'attempt', 'step', 'ok', 'detail'];

    protected function casts(): array
    {
        return ['attempt' => 'integer', 'ok' => 'boolean'];
    }
}
