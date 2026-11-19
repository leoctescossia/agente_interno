<?php

namespace App\Domain\Flow;

use App\Domain\Flow\Exceptions\FlowRuntimeError;

/**
 * Fluxo compilado (normalizado e validado), como gravado em flow_versions.compiled.
 */
final readonly class CompiledFlow
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data) {}

    public function name(): string
    {
        return (string) $this->data['fluxo'];
    }

    public function initialStep(): string
    {
        return (string) $this->data['etapa_inicial'];
    }

    public function hasStep(string $id): bool
    {
        return isset($this->data['etapas'][$id]);
    }

    /** @return array<string, mixed> */
    public function step(string $id): array
    {
        return $this->data['etapas'][$id] ?? throw new FlowRuntimeError("Etapa inexistente no fluxo: $id");
    }

    /** @return array<string, string> id da etapa => título */
    public function stepTitles(): array
    {
        return array_map(fn (array $s) => (string) ($s['titulo'] ?? ''), $this->data['etapas'] ?? []);
    }

    /** @return array<string, array<string, mixed>> campo => definição (type, x-validador, x-pii…) */
    public function fields(): array
    {
        return $this->data['campos'] ?? [];
    }

    public function hasField(string $campo): bool
    {
        return isset($this->data['campos'][$campo]);
    }

    /** @return list<array{quando: string, acao: array<string, mixed>}> */
    public function globalTriggers(): array
    {
        return $this->data['gatilhos_globais'] ?? [];
    }

    /** @return array<string, array{tipo: string, padrao: mixed, descricao?: string}> */
    public function parameters(): array
    {
        return $this->data['parametros'] ?? [];
    }
}
