<?php

namespace App\Domain\Panel;

use Filament\Support\Contracts\HasLabel;

enum Role: string implements HasLabel
{
    /** Tudo, em todos os tenants: configuração (fluxo, parâmetros, templates, base), usuários. */
    case Admin = 'admin';
    /** Opera conversas: handoff, edição de estado, reentrega, simulador, dry-run. */
    case Operador = 'operador';
    /** Somente leitura. */
    case Leitura = 'leitura';

    public function getLabel(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Operador => 'Operador',
            self::Leitura => 'Leitura',
        };
    }
}
