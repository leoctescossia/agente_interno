<?php

namespace App\Domain\Knowledge\Tools;

final readonly class ToolResult
{
    /** @param array<string, mixed> $output */
    public function __construct(public bool $ok, public array $output = [], public bool $cacheHit = false, public ?string $error = null) {}
}
