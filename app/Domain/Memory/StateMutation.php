<?php

namespace App\Domain\Memory;

/** Uma alteração (ou tentativa recusada) no estado. Vira uma linha de state_events no commit. */
final readonly class StateMutation
{
    public function __construct(
        public string $path,
        public mixed $before,
        public mixed $after,
        public bool $accepted,
        public string $origin,
        public string $reason,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['path' => $this->path, 'before' => $this->before, 'after' => $this->after, 'accepted' => $this->accepted, 'origin' => $this->origin, 'reason' => $this->reason];
    }
}
