<?php

namespace App\Domain\Memory;

/**
 * Envelope de um campo do estado: {valor, fonte, confianca, confirmado_em, mensagem_origem}.
 */
final readonly class FieldValue
{
    public function __construct(
        public mixed $valor,
        public Fonte $fonte,
        public ?float $confianca = null,
        public ?string $confirmadoEm = null,
        public ?string $mensagemOrigem = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['valor'] ?? null,
            Fonte::from((string) $data['fonte']),
            isset($data['confianca']) ? (float) $data['confianca'] : null,
            $data['confirmado_em'] ?? null,
            $data['mensagem_origem'] ?? null,
        );
    }

    /** @return array{valor: mixed, fonte: string, confianca: float|null, confirmado_em: string|null, mensagem_origem: string|null} */
    public function toArray(): array
    {
        return [
            'valor' => $this->valor,
            'fonte' => $this->fonte->value,
            'confianca' => $this->confianca,
            'confirmado_em' => $this->confirmadoEm,
            'mensagem_origem' => $this->mensagemOrigem,
        ];
    }

    public function sameValueAs(self $other): bool
    {
        return self::normalize($this->valor) === self::normalize($other->valor);
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
        }

        return $value;
    }
}
