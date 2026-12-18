<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Knowledge\KnowledgeBase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Decide propostas dos gerentes (D-121). Aprovar aplica a mudança na hora (prompt e modelo viram uma
 * nova versão publicada do agente; parâmetro vira uma nova versão do fluxo ativo; item da base vira uma
 * versão a aprovar depois da indexação). Mudança de fluxo é marcada como aceita: a pessoa faz no editor.
 * Se o alvo mudou desde a proposta, ela fica obsoleta em vez de sobrescrever outra alteração.
 */
final class ProposalService
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly WorkflowService $workflows,
        private readonly KnowledgeBase $knowledge,
    ) {}

    /**
     * @param  array<string, mixed>  $edits  ajustes da pessoa antes de aprovar (ex.: `prompt`)
     *
     * @throws ValidationException
     */
    public function approve(ManagementProposal $proposal, string $actor, array $edits = [], ?string $note = null): ManagementProposal
    {
        if ($proposal->status !== ManagementProposal::PENDING) {
            throw ValidationException::withMessages(['proposal' => 'Esta proposta já foi decidida.']);
        }

        return DB::transaction(function () use ($proposal, $actor, $edits, $note): ManagementProposal {
            $notes = "Proposta de {$proposal->manager->name} aprovada por ".str_replace('painel:', '', $actor).": {$proposal->title}";
            [$status, $result] = match ($proposal->kind) {
                ManagementProposal::PROMPT => $this->applyToAgent($proposal, $notes, function (Agent $a) use ($proposal, $edits): void {
                    $a->prompt = trim((string) ($edits['prompt'] ?? $proposal->payload['prompt']));
                    // O texto aprovado vale como está: gerar de novo pelas instruções o perderia.
                    $a->prompt_mode = Agent::MODE_MANUAL;
                }),
                ManagementProposal::MODEL => $this->applyToAgent($proposal, $notes, function (Agent $a) use ($proposal): void {
                    $model = ProviderModel::query()->where('enabled', true)->whereKey((string) $proposal->payload['provider_model_id'])->first();
                    $fallbackId = $proposal->payload['fallback_model_id'] ?? null;
                    if ($model === null || ($fallbackId !== null && ! ProviderModel::query()->where('enabled', true)->whereKey($fallbackId)->exists())) {
                        throw ValidationException::withMessages(['proposal' => 'O modelo proposto não está mais habilitado.']);
                    }
                    $a->provider_model_id = $model->id;
                    if (array_key_exists('fallback_model_id', $proposal->payload) && $fallbackId !== null) {
                        $a->fallback_model_id = $fallbackId;
                    }
                    if ($a->fallback_model_id === $a->provider_model_id) {
                        $a->fallback_model_id = null;
                    }
                }),
                ManagementProposal::KNOWLEDGE => $this->applyKnowledge($proposal, $actor, $edits),
                ManagementProposal::PARAMETER => $this->applyParameter($proposal, $actor, $notes),
                ManagementProposal::ACTIVATE_FLOW => $this->applyActivation($proposal, $actor, $notes),
                default => [ManagementProposal::ACCEPTED, ['mensagem' => 'Aceita: faça a mudança no editor de fluxos.']],
            };
            $proposal->forceFill(['status' => $status, 'result' => $result, 'decided_by' => $actor, 'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 2000) : null])->save();

            return $proposal;
        });
    }

    public function reject(ManagementProposal $proposal, string $actor, ?string $note): ManagementProposal
    {
        if ($proposal->status !== ManagementProposal::PENDING) {
            throw ValidationException::withMessages(['proposal' => 'Esta proposta já foi decidida.']);
        }
        $proposal->forceFill(['status' => ManagementProposal::REJECTED, 'decided_by' => $actor, 'decided_at' => now(),
            'decision_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 2000) : null])->save();

        return $proposal;
    }

    /**
     * @param  \Closure(Agent): void  $change
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function applyToAgent(ManagementProposal $proposal, string $notes, \Closure $change): array
    {
        $agent = Agent::query()->active()->lockForUpdate()->find($proposal->target_agent_id);
        if ($agent === null) {
            return [ManagementProposal::STALE, ['mensagem' => 'O agente foi arquivado.']];
        }
        if ($agent->published_version_id !== ($proposal->before['version_id'] ?? null)) {
            return [ManagementProposal::STALE, ['mensagem' => 'O agente foi publicado de novo depois da proposta: ela foi feita sobre outra versão.']];
        }
        if ($agent->hasUnpublishedChanges()) {
            throw ValidationException::withMessages(['proposal' => "{$agent->name} tem alterações não publicadas no rascunho. Publique ou descarte antes de aprovar, para não publicá-las junto."]);
        }
        $change($agent);
        $agent->save();
        $version = $this->agents->publish($agent, 'gestao:'.$proposal->manager->key, $notes);

        return [ManagementProposal::APPLIED, ['mensagem' => "{$agent->name} publicado na versão {$version->version}.", 'agent_version' => $version->version]];
    }

    /**
     * @param  array<string, mixed>  $edits
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function applyKnowledge(ManagementProposal $proposal, string $actor, array $edits): array
    {
        $payload = $proposal->payload;
        $version = $this->knowledge->addVersion(
            mb_substr(trim((string) ($edits['title'] ?? $payload['title'])), 0, 200),
            (string) $payload['category'],
            trim((string) ($edits['content'] ?? $payload['content'])),
            $actor,
        );

        return [ManagementProposal::APPLIED, ['mensagem' => "Item cadastrado na base (v{$version->version}). Aprove em Base de conhecimento quando a indexação terminar.",
            'document_id' => $version->document_id]];
    }

    /**
     * Publica e ativa o fluxo do gerente, se nada mudou desde a proposta: nem o fluxo dele, nem o
     * fluxo ativo (senão ativar descartaria uma mudança feita depois por uma pessoa).
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function applyActivation(ManagementProposal $proposal, string $actor, string $notes): array
    {
        $flow = Workflow::query()->whereNull('archived_at')->lockForUpdate()->whereKey((string) $proposal->payload['workflow_id'])->first();
        if ($flow === null) {
            return [ManagementProposal::STALE, ['mensagem' => 'O fluxo proposto foi arquivado.']];
        }
        if (ProposalFactory::graphSha($flow->graph) !== $proposal->payload['graph_sha']) {
            return [ManagementProposal::STALE, ['mensagem' => "O rascunho de {$flow->name} mudou depois da proposta. Revise no editor ou espere uma nova proposta."]];
        }
        $active = Workflow::query()->where('active', true)->first();
        if ($active?->id !== ($proposal->before['workflow_id'] ?? null) || $active?->published_version_id !== ($proposal->before['version_id'] ?? null)) {
            return [ManagementProposal::STALE, ['mensagem' => 'O fluxo ativo mudou depois da proposta: ativar agora descartaria essa mudança.']];
        }
        $version = $this->workflows->publish($flow, $actor, $notes);
        $this->workflows->activate($flow->fresh() ?? $flow);

        return [ManagementProposal::APPLIED, ['mensagem' => "{$flow->name} publicado na {$version->label()} e ativo: atende os clientes a partir de agora.", 'workflow_id' => $flow->id]];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function applyParameter(ManagementProposal $proposal, string $actor, string $notes): array
    {
        $workflow = Workflow::query()->with('publishedVersion')->where('active', true)->lockForUpdate()->first();
        $published = $workflow?->publishedVersion;
        if ($workflow === null || $published === null) {
            return [ManagementProposal::STALE, ['mensagem' => 'Não há fluxo ativo publicado.']];
        }
        if ($workflow->graph != $published->graph) {
            throw ValidationException::withMessages(['proposal' => "O fluxo {$workflow->name} tem alterações não publicadas. Publique ou descarte o rascunho antes de aprovar, para não publicá-las junto."]);
        }
        $key = (string) $proposal->payload['parametro'];
        $graph = $published->graph;
        $graph['params'] = [...(array) ($graph['params'] ?? []), $key => $proposal->payload['valor']];
        $this->workflows->saveDraft($workflow, $graph);
        $version = $this->workflows->publish($workflow, $actor, $notes);

        return [ManagementProposal::APPLIED, ['mensagem' => "{$workflow->name} publicado na {$version->label()} com `$key` = ".json_encode($proposal->payload['valor']).'.']];
    }
}
