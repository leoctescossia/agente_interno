<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Knowledge\KnowledgeBase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Decide propostas dos gerentes (D-121) e, para o modelo do atendente, dos supervisores (D-150). Aprovar aplica a mudança na hora (prompt e modelo viram uma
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
                    $patch = PromptPatch::editsOf($proposal->payload);
                    $a->prompt = match (true) {
                        isset($edits['prompt']) => trim((string) $edits['prompt']),
                        $patch !== null => PromptPatch::apply($a->prompt, $patch),
                        default => trim((string) $proposal->payload['prompt']),
                    };
                    // O texto aprovado vale como está: gerar de novo pelas instruções o perderia.
                    $a->prompt_mode = Agent::MODE_MANUAL;
                }, patchable: ! isset($edits['prompt'])),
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
                ManagementProposal::GUIDANCE => $this->archiveGuidance($proposal),
                default => [ManagementProposal::ACCEPTED, ['mensagem' => 'Aceita: faça a mudança no editor de fluxos.']],
            };
            $proposal->forceFill(['status' => $status, 'result' => $result, 'decided_by' => $actor, 'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 2000) : null])->save();
            if ($status !== ManagementProposal::STALE) {
                $this->settleAlert($proposal, $actor);
            }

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
        $this->settleAlert($proposal, $actor);

        return $proposal;
    }

    /** Decidida a última correção de um aviso de delírio, ele se fecha; daí em diante só contam casos novos (D-152). */
    private function settleAlert(ManagementProposal $proposal, string $actor): void
    {
        if ($proposal->alert_id !== null && ! ManagementProposal::query()->where('alert_id', $proposal->alert_id)->where('status', ManagementProposal::PENDING)->exists()) {
            AgentAlert::query()->whereKey($proposal->alert_id)->whereNull('closed_at')->update(['closed_at' => now(), 'closed_by' => $actor]);
        }
    }

    /**
     * @param  \Closure(Agent): void  $change
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function applyToAgent(ManagementProposal $proposal, string $notes, \Closure $change, bool $patchable = false): array
    {
        $agent = Agent::query()->active()->lockForUpdate()->find($proposal->target_agent_id);
        if ($agent === null) {
            return [ManagementProposal::STALE, ['mensagem' => 'O agente foi arquivado.']];
        }
        // Troca de modelo só depende do modelo: um ajuste de prompt publicado no meio do caminho não a invalida.
        $same = $proposal->kind === ManagementProposal::MODEL
            ? $agent->publishedVersion?->provider_model_id === ($proposal->before['provider_model_id'] ?? null) && $agent->publishedVersion?->fallback_model_id === ($proposal->before['fallback_model_id'] ?? null)
            : $agent->published_version_id === ($proposal->before['version_id'] ?? null);
        // Troca de trechos (D-152) vale em outra versão, se os trechos continuam lá, iguais.
        $patch = $patchable ? PromptPatch::editsOf($proposal->payload) : null;
        if (! $same && $patch !== null) {
            try {
                PromptPatch::apply((string) $agent->publishedVersion?->prompt, $patch);
                $same = true;
            } catch (InvalidArgumentException) {
                // o trecho mudou: a proposta ficou obsoleta
            }
        }
        if (! $same) {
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

    /** @return array{0: string, 1: array<string, mixed>} */
    private function archiveGuidance(ManagementProposal $proposal): array
    {
        $ids = array_column((array) $proposal->payload['orientacoes'], 'id');
        $count = AgentFeedback::query()->whereIn('id', $ids)->where('agent_id', $proposal->target_agent_id)->where('active', true)->update(['active' => false, 'archived_by' => 'gestao:'.$proposal->manager->key]);

        return $count === 0
            ? [ManagementProposal::STALE, ['mensagem' => 'As orientações já tinham sido arquivadas.']]
            : [ManagementProposal::APPLIED, ['mensagem' => $count === 1 ? 'Orientação retirada: o agente não a lê mais.' : "$count orientações retiradas: o agente não as lê mais."]];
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
