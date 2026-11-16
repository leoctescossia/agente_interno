<?php

namespace App\Domain\Memory;

/**
 * Estado estruturado de uma conversa (imutável; mudanças passam pelo StateWorkspace).
 *
 * core: campos universais do núcleo (etapa, tentativas, ultima_pergunta, aguardando_resposta, documentos…)
 * dados: campos declarados pelo fluxo, cada um com o envelope de FieldValue.
 */
final readonly class ConversationState
{
    /**
     * @param  array<string, mixed>  $core
     * @param  array<string, array<string, mixed>>  $dados
     */
    public function __construct(
        public array $core = [],
        public array $dados = [],
        public int $version = 0,
        public ?string $flowVersionId = null,
    ) {}

    public function etapa(): ?string
    {
        $etapa = $this->core['etapa'] ?? null;

        return is_string($etapa) ? $etapa : null;
    }

    public function field(string $campo): ?FieldValue
    {
        return isset($this->dados[$campo]) ? FieldValue::fromArray($this->dados[$campo]) : null;
    }

    public function tentativas(string $etapa): int
    {
        return (int) ($this->core['tentativas'][$etapa] ?? 0);
    }
}
