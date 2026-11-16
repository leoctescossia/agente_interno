<?php

namespace App\Domain\Flow;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\Exceptions\FlowRuntimeError;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Tenancy\Models\Tenant;

/**
 * Qual versão de fluxo uma conversa usa: a versão em que ela começou (fixada) ou, se for nova,
 * a versão publicada do fluxo do tenant (settings.fluxo, ou o único fluxo cadastrado).
 */
final class FlowRepository
{
    public function versionFor(Conversation $conversation, Tenant $tenant): FlowVersion
    {
        if ($conversation->flow_version_id !== null) {
            return FlowVersion::query()->findOrFail($conversation->flow_version_id);
        }

        $definition = $this->definitionFor($tenant);
        $version = $definition->publishedVersion ?? throw new FlowRuntimeError("Fluxo `{$definition->name}` não tem versão publicada.");

        return $version;
    }

    public function definitionFor(Tenant $tenant): FlowDefinition
    {
        $name = $tenant->setting('fluxo');
        $query = FlowDefinition::query()->with('publishedVersion');

        if (is_string($name) && $name !== '') {
            return $query->where('name', $name)->first() ?? throw new FlowRuntimeError("Fluxo `$name` (settings.fluxo) não existe.");
        }

        $definitions = $query->limit(2)->get();
        if ($definitions->count() !== 1) {
            throw new FlowRuntimeError('Defina settings.fluxo do tenant: há '.($definitions->isEmpty() ? 'nenhum fluxo' : 'mais de um fluxo').' cadastrado.');
        }

        /** @var FlowDefinition */
        return $definitions->first();
    }
}
