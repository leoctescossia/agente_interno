<?php

namespace App\Domain\Flow\Templates;

use App\Domain\Flow\Models\MessageTemplate;

final class TemplateRepository
{
    public function forFlow(?string $flowDefinitionId): TemplateSet
    {
        $rows = MessageTemplate::query()
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('flow_definition_id')->when($flowDefinitionId !== null, fn ($q) => $q->orWhere('flow_definition_id', $flowDefinitionId)))
            ->orderByRaw('flow_definition_id IS NOT NULL')
            ->get();

        $templates = [];
        foreach ($rows as $row) {
            $templates[$row->key] = $row; // as do fluxo vêm por último e sobrescrevem as do tenant
        }

        return new TemplateSet($templates);
    }

    /**
     * Grava uma nova versão do template se o conteúdo mudou (a anterior fica inativa, para histórico).
     *
     * @param  array{mode: string, body: string, variables: list<string>, required_snippets: list<string>}  $definition
     */
    public function upsert(?string $flowDefinitionId, string $key, array $definition, ?string $actor = null): MessageTemplate
    {
        $current = MessageTemplate::query()->where('flow_definition_id', $flowDefinitionId)->where('key', $key)
            ->where('active', true)->first();

        if ($current !== null && $current->body === $definition['body'] && $current->mode === $definition['mode']
            && $current->required_snippets === $definition['required_snippets']) {
            return $current;
        }

        $version = (int) MessageTemplate::query()->where('flow_definition_id', $flowDefinitionId)->where('key', $key)->max('version') + 1;
        $current?->update(['active' => false]);

        return MessageTemplate::create([
            'flow_definition_id' => $flowDefinitionId,
            'key' => $key,
            'mode' => $definition['mode'],
            'body' => $definition['body'],
            'variables' => $definition['variables'],
            'required_snippets' => $definition['required_snippets'],
            'version' => $version,
            'active' => true,
            'updated_by' => $actor,
        ]);
    }
}
