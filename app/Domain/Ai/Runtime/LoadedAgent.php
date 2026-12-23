<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Providers\Models\ProviderModel;

/**
 * Agente pronto para executar: versão publicada, modelos, o nó do grafo onde está e as orientações
 * ativas da supervisão (D-120).
 */
final readonly class LoadedAgent
{
    public function __construct(
        public Agent $agent,
        public AgentVersion $version,
        public ProviderModel $model,
        public ?ProviderModel $fallback,
        public string $nodeId,
        /** @var list<array{de: string, tipo: string, texto: string}> */
        public array $guidance = [],
    ) {}

    public function at(string $nodeId): self
    {
        return new self($this->agent, $this->version, $this->model, $this->fallback, $nodeId, $this->guidance);
    }

    public function key(): string
    {
        return $this->agent->key;
    }

    public function name(): string
    {
        return $this->version->name;
    }
}
