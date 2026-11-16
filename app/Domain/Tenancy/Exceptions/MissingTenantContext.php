<?php

namespace App\Domain\Tenancy\Exceptions;

use LogicException;

/** Consulta ou escrita em tabela de tenant sem tenant definido. Sempre um bug. */
final class MissingTenantContext extends LogicException
{
    public function __construct(string $message = 'Operação em dado de tenant sem TenantContext definido.')
    {
        parent::__construct($message);
    }
}
