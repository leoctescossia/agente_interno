<?php

namespace App\Domain\Llm;

final readonly class TranscriptionResponse
{
    /** @param float|null $seconds duração cobrada; null quando o provedor não informa */
    public function __construct(public string $text, public string $model, public ?float $seconds) {}
}
