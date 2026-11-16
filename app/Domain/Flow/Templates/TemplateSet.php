<?php

namespace App\Domain\Flow\Templates;

use App\Domain\Flow\Models\MessageTemplate;

/** Templates ativos disponíveis para um fluxo (os do fluxo têm precedência sobre os do tenant). */
final readonly class TemplateSet
{
    /** @param array<string, MessageTemplate> $templates */
    public function __construct(private array $templates) {}

    public function has(string $key): bool
    {
        return isset($this->templates[$key]);
    }

    public function get(string $key): ?MessageTemplate
    {
        return $this->templates[$key] ?? null;
    }

    /** @return array<string, MessageTemplate> */
    public function all(): array
    {
        return $this->templates;
    }

    /** @return array<string, list<string>> chave => variáveis (para o compilador) */
    public function variablesByKey(): array
    {
        return array_map(fn (MessageTemplate $t) => $t->variables, $this->templates);
    }

    /** @return array<string, array{id: string, version: int}> versões usadas (auditoria do turno) */
    public function versions(): array
    {
        return array_map(fn (MessageTemplate $t) => ['id' => $t->id, 'version' => $t->version], $this->templates);
    }
}
