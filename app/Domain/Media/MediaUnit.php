<?php

namespace App\Domain\Media;

use Closure;

/** Uma unidade de análise: imagem, ou uma página de PDF. */
final class MediaUnit
{
    private ?string $high = null;

    /**
     * @param  Closure(): string  $highLoader  variante de alta resolução (gerada só se houver extração)
     * @param  (Closure(): string)|null  $topLoader  parte de cima ampliada (só foto), usada na segunda leitura
     * @param  array{foco: float, brilho: float, reflexo: float, largura: int, altura: int}|null  $metrics
     */
    public function __construct(
        public readonly int $page,
        public readonly string $low,
        private readonly Closure $highLoader,
        public readonly ?string $text,
        public readonly ?array $metrics,
        public readonly bool $fromPdf = false,
        private readonly ?Closure $topLoader = null,
    ) {}

    public function high(): string
    {
        return $this->high ??= ($this->highLoader)();
    }

    public function top(): ?string
    {
        return $this->topLoader !== null ? ($this->topLoader)() : null;
    }
}
