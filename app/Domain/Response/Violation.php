<?php

namespace App\Domain\Response;

final readonly class Violation
{
    public function __construct(public string $rule, public ?string $itemId, public string $detail) {}

    /** @return array{regra: string, item: string|null, detalhe: string} */
    public function toArray(): array
    {
        return ['regra' => $this->rule, 'item' => $this->itemId, 'detalhe' => $this->detail];
    }
}
