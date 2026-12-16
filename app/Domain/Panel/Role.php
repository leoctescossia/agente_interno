<?php

namespace App\Domain\Panel;

enum Role: string
{
    /** Tudo, em todos os tenants: provedores, agentes, fluxos, base, usuários e auditoria. */
    case Admin = 'admin';
    /** Opera conversas: edição de estado, reentrega, simulador, reexecução em teste. */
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
