<?php

namespace App\Domain\Memory;

use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonInterface;

/**
 * Por quantos dias os agentes lembram do que foi conversado (D-171). Só muda o que entra no contexto: as
 * mensagens continuam guardadas no painel, e a etapa e os dados do cliente continuam valendo.
 */
final class MemoryWindow
{
    /** Chave nas configurações da empresa; nulo = sem limite. */
    public const SETTING = 'memoria.dias';

    public const MAX_DAYS = 365;

    public static function days(Tenant $tenant): ?int
    {
        $days = data_get($tenant->settings, self::SETTING);

        return is_int($days) && $days > 0 ? $days : null;
    }

    /** Mensagens anteriores a este momento ficam fora da memória. */
    public static function since(Tenant $tenant, ?CarbonInterface $reference = null): ?CarbonInterface
    {
        $days = self::days($tenant);

        return $days === null ? null : ($reference ?? now())->copy()->subDays($days);
    }
}
