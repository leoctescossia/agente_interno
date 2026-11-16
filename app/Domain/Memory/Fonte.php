<?php

namespace App\Domain\Memory;

/** Origem de um dado do estado (§7 do prompt). */
enum Fonte: string
{
    case Confirmado = 'confirmado';
    case Inferido = 'inferido';
    case Documento = 'documento';
    case Externo = 'externo';
}
