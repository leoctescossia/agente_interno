<?php

namespace App\Domain\Response;

use App\Domain\Flow\Templates\ResolvedItem;

final readonly class ComposedResponse
{
    /**
     * @param  list<ResolvedItem>  $items
     * @param  list<array<string, mixed>>  $validation  tentativas e violações (auditoria do turno)
     */
    public function __construct(
        public array $items,
        public array $validation,
        public ?string $handoffReason = null,
    ) {}
}
