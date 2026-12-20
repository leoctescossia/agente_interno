<?php

namespace App\Domain\Ai\Agents;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Providers\Models\ProviderModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Criação, publicação e restauração de agentes. */
final class AgentService
{
    /** @param array<string, mixed> $attributes */
    public function create(array $attributes): Agent
    {
        $agent = new Agent($attributes);
        $agent->key = $this->uniqueKey((string) $attributes['name']);
        $agent->save();

        return $agent;
    }

    /** Identificador estável a partir do nome (`atendimento_inicial`), único entre os agentes ativos. */
    public function uniqueKey(string $name, ?string $ignoreId = null): string
    {
        $base = Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(50, '')->value();
        $base = $base !== '' ? $base : 'agente';
        $key = $base;
        for ($i = 2; Agent::query()->active()->where('key', $key)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists(); $i++) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    /**
     * Publica o rascunho como nova versão. Exige modelo habilitado e prompt.
     *
     * @throws ValidationException
     */
    public function publish(Agent $agent, string $actor, ?string $notes = null): AgentVersion
    {
        $errors = [];
        $model = $agent->provider_model_id !== null ? ProviderModel::query()->find($agent->provider_model_id) : null;
        if ($model === null || ! $model->enabled) {
            $errors['provider_model_id'] = 'Escolha um modelo habilitado em Provedores e modelos.';
        }
        if ($agent->fallback_model_id !== null && ! (ProviderModel::query()->find($agent->fallback_model_id)->enabled ?? false)) {
            $errors['fallback_model_id'] = 'O modelo de contingência não está habilitado.';
        }
        if ($agent->isSupervisor() && ! $agent->isModelExpert() && Agent::supervisionSettings($agent->settings)['supervisiona'] === []) {
            $errors['supervision'] = Agent::supervisionSettings($agent->settings)['nivel'] === Agent::LEVEL_MANAGER
                ? 'Escolha ao menos um supervisor para este gerente.'
                : 'Escolha ao menos um agente de atendimento para este supervisor supervisionar.';
        }
        if (trim($agent->prompt) === '') {
            $errors['prompt'] = $agent->prompt_mode === Agent::MODE_GENERATED
                ? 'Gere o prompt a partir das instruções (ou escreva-o) antes de publicar.'
                : 'Escreva o prompt antes de publicar.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($agent, $actor, $notes): AgentVersion {
            $locked = Agent::query()->lockForUpdate()->findOrFail($agent->id);
            $next = (int) AgentVersion::query()->where('agent_id', $locked->id)->max('version') + 1;

            $version = AgentVersion::create([
                'agent_id' => $locked->id,
                'version' => $next,
                ...$locked->only(Agent::VERSIONED),
                'notes' => $notes !== null ? mb_substr($notes, 0, 500) : null,
                'published_by' => $actor,
            ]);
            $locked->forceFill(['published_version_id' => $version->id])->save();
            $agent->setRawAttributes($locked->getAttributes(), true);
            $agent->unsetRelation('publishedVersion');

            return $version;
        });
    }

    /** Copia uma versão para o rascunho (para editar ou republicar). */
    public function restoreToDraft(Agent $agent, AgentVersion $version): void
    {
        $agent->fill($version->only(Agent::VERSIONED))->save();
    }
}
