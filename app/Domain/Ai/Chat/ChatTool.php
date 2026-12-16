<?php

namespace App\Domain\Ai\Chat;

/** Ferramenta oferecida ao modelo. `parameters` é um JSON Schema de objeto. */
final readonly class ChatTool
{
    /** @param array<string, mixed> $parameters */
    public function __construct(
        public string $name,
        public string $description,
        public array $parameters,
    ) {}
}
