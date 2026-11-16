<?php

namespace App\Domain\Knowledge\Tools;

/**
 * Capacidade registrada (§10 do prompt). Chamada pelo BACKEND, nunca diretamente pelo modelo,
 * com entrada validada pelo schema. Um "especialista" que seja agente LLM no futuro segue o
 * mesmo contrato: entrada e saída estruturadas, sem falar com o cliente.
 */
interface Tool
{
    public function name(): string;

    public function description(): string;

    /** @return array<string, mixed> JSON Schema da entrada */
    public function inputSchema(): array;

    /** Versão dos dados de que o resultado depende (o cache vale enquanto ela não muda). */
    public function cacheRevision(): string;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(array $input, ToolContext $context): array;
}
