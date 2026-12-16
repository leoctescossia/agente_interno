<?php

namespace App\Domain\Ai\Workflows;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Rascunho, publicação e ativação de fluxos. */
final class WorkflowService
{
    public function __construct(private readonly GraphValidator $validator) {}

    public function create(string $name, string $description = ''): Workflow
    {
        return Workflow::create(['name' => $name, 'description' => $description, 'graph' => Graph::starter()]);
    }

    /** @param array<string, mixed> $graph */
    public function saveDraft(Workflow $workflow, array $graph): void
    {
        $workflow->graph = Graph::fromArray($graph)->toArray();
        $workflow->save();
    }

    /**
     * Publica o rascunho. Agentes com prompt gerado cuja vizinhança mudou (etapas, passagens de vez,
     * consultas, campos) ficam marcados como "prompt desatualizado".
     *
     * @throws ValidationException
     */
    public function publish(Workflow $workflow, string $actor, ?string $notes = null): WorkflowVersion
    {
        $graph = Graph::fromArray($workflow->graph);
        $problems = $this->validator->problems($graph);
        if ($problems !== []) {
            throw ValidationException::withMessages(['graph' => array_map(fn ($p) => $p['message'], $problems)]);
        }

        return DB::transaction(function () use ($workflow, $graph, $actor, $notes): WorkflowVersion {
            $locked = Workflow::query()->lockForUpdate()->findOrFail($workflow->id);
            $previous = $locked->published_version_id !== null ? WorkflowVersion::query()->find($locked->published_version_id) : null;

            $version = WorkflowVersion::create([
                'workflow_id' => $locked->id,
                'version' => (int) WorkflowVersion::query()->where('workflow_id', $locked->id)->max('version') + 1,
                'graph' => $graph->toArray(),
                'notes' => $notes !== null ? mb_substr($notes, 0, 500) : null,
                'published_by' => $actor,
            ]);
            $locked->forceFill(['published_version_id' => $version->id])->save();
            $workflow->setRawAttributes($locked->getAttributes(), true);

            $this->flagOutdatedPrompts($graph, $previous?->toGraph());

            return $version;
        });
    }

    /** Torna este o fluxo que atende as conversas do tenant (precisa estar publicado). */
    public function activate(Workflow $workflow): void
    {
        if ($workflow->published_version_id === null) {
            throw ValidationException::withMessages(['workflow' => 'Publique o fluxo antes de ativá-lo.']);
        }
        DB::transaction(function () use ($workflow): void {
            Workflow::query()->where('active', true)->whereKeyNot($workflow->id)->update(['active' => false]);
            $workflow->forceFill(['active' => true])->save();
        });
    }

    /** Copia uma versão para o rascunho. */
    public function restoreToDraft(Workflow $workflow, WorkflowVersion $version): void
    {
        $workflow->graph = $version->graph;
        $workflow->save();
    }

    private function flagOutdatedPrompts(Graph $graph, ?Graph $previous): void
    {
        $changed = [];
        foreach ($graph->agentIds() as $agentId) {
            if ($previous === null || WorkflowRepository::neighborhood($graph, $agentId) != WorkflowRepository::neighborhood($previous, $agentId)) {
                $changed[] = $agentId;
            }
        }
        if ($changed !== []) {
            Agent::query()->whereIn('id', $changed)->where('prompt_mode', Agent::MODE_GENERATED)->where('prompt', '!=', '')
                ->update(['prompt_outdated' => true]);
        }
    }
}
