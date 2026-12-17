<?php

namespace App\Domain\Ai\Supervision;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Opção das Configurações (D-127): no modo local, as respostas da aba Conversa do agente passam
 * pela supervisão como um atendimento real. Fica guardada no tenant e só vale no modo local.
 */
final class TestSupervision
{
    public const SETTING = 'testes.supervisao';

    public static function available(): bool
    {
        return (bool) config('ane.local_mode') && ! app()->isProduction();
    }

    public static function enabled(Tenant $tenant): bool
    {
        return self::available() && data_get($tenant->settings, self::SETTING) === true;
    }
}
