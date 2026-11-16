<?php

namespace App\Domain\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Base dos models do domínio: UUID v7 e datas com milissegundos.
 * O formato padrão do Laravel para Postgres descarta os milissegundos, e o debounce,
 * a ordem das mensagens e as latências dependem deles.
 */
abstract class DomainModel extends Model
{
    use HasUuids;

    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.vP';
    }
}
