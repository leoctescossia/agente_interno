<?php

namespace App\Domain\Ai\Chat;

/**
 * Tokens de uma chamada, normalizados: `input` é o total de entrada (inclui o lido e o escrito
 * no cache); `reasoning` já está contido em `output`.
 */
final readonly class ChatUsage
{
    public function __construct(
        public int $input = 0,
        public int $cachedRead = 0,
        public int $cacheWrite = 0,
        public int $output = 0,
        public int $reasoning = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self($this->input + $other->input, $this->cachedRead + $other->cachedRead,
            $this->cacheWrite + $other->cacheWrite, $this->output + $other->output, $this->reasoning + $other->reasoning);
    }
}
