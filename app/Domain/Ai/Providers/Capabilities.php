<?php

namespace App\Domain\Ai\Providers;

/**
 * Capacidades de um modelo. Vêm do catálogo do provedor quando ele informa, e podem ser
 * ajustadas no painel. O gateway nunca envia um recurso que o modelo não suporta.
 */
final readonly class Capabilities
{
    public const KEYS = ['tools', 'vision', 'structured_output', 'reasoning', 'effort'];

    public const LABELS = [
        'tools' => 'Ferramentas',
        'vision' => 'Imagens',
        'structured_output' => 'Saída estruturada',
        'reasoning' => 'Raciocínio',
        'effort' => 'Nível de esforço',
    ];

    public function __construct(
        public bool $tools = true,
        public bool $vision = false,
        public bool $structuredOutput = false,
        public bool $reasoning = false,
        public bool $effort = false,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            tools: (bool) ($data['tools'] ?? true),
            vision: (bool) ($data['vision'] ?? false),
            structuredOutput: (bool) ($data['structured_output'] ?? false),
            reasoning: (bool) ($data['reasoning'] ?? false),
            effort: (bool) ($data['effort'] ?? false),
        );
    }

    /** @return array<string, bool> */
    public function toArray(): array
    {
        return ['tools' => $this->tools, 'vision' => $this->vision, 'structured_output' => $this->structuredOutput,
            'reasoning' => $this->reasoning, 'effort' => $this->effort];
    }
}
