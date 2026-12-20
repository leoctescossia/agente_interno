<?php

namespace App\Domain\Ai\Team;

use App\Domain\Tenancy\Models\Tenant;

/** Opções das equipes, guardadas no tenant (Configurações do painel); sem valor, vale config('ane.team'). */
final class TeamSettings
{
    public const MEETINGS = 'equipe.reunioes';

    public const CSAT = 'equipe.csat';

    /** Conversas do simulador contam nos índices (útil enquanto não há clientes reais). */
    public const SIMULATOR = 'equipe.simulador';

    /** Desde quando as reuniões estão ligadas: antes disso nenhuma conta como perdida. */
    public const SINCE = 'equipe.reunioes_desde';

    public static function meetings(Tenant $tenant): bool
    {
        return (bool) data_get($tenant->settings, self::MEETINGS, config('ane.team.meetings'));
    }

    public static function csat(Tenant $tenant): bool
    {
        return (bool) data_get($tenant->settings, self::CSAT, config('ane.team.csat'));
    }

    public static function simulator(Tenant $tenant): bool
    {
        return (bool) data_get($tenant->settings, self::SIMULATOR, config('ane.local_mode'));
    }

    /** @param array<string, mixed> $values */
    public static function save(Tenant $tenant, array $values): void
    {
        $tenant->refresh();
        $settings = $tenant->settings;
        foreach ($values as $key => $value) {
            data_set($settings, $key, $value);
        }
        $tenant->forceFill(['settings' => $settings])->save();
    }
}
