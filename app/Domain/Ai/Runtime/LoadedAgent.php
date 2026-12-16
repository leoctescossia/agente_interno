<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Providers\Models\ProviderModel;

/** Agente pronto para executar: versão publicada, modelos e o nó do grafo onde está. */
final readonly class LoadedAgent
{
    public function __construct(
        public Agent $agent,
        public AgentVersion $version,
        public ProviderModel $model,
        public ?ProviderModel $fallback,
        public string $nodeId,
    ) {}

    public function key(): string
    {
        return $this->agent->key;
    }

    public function name(): string
    {
        return $this->version->name;
    }
}
