<?php

namespace App\Domain\Ai\Providers;

/** Modelo como o provedor o descreve na listagem (catálogo). */
final readonly class ModelInfo
{
    /**
     * @param  array<string, bool>  $capabilities  ver Capabilities::KEYS
     * @param  array{input?: int|null, cached_input?: int|null, cache_write?: int|null, output?: int|null}  $prices  micro-USD/Mtok
     */
    public function __construct(
        public string $id,
        public string $label,
        public array $capabilities = [],
        public ?int $contextWindow = null,
        public ?int $maxOutputTokens = null,
        public array $prices = [],
    ) {}
}
