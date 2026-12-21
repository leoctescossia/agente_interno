<?php

namespace App\Domain\Webhooks;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Webhooks\Models\ConversationAssignment;
use App\Domain\Webhooks\Models\TeamWebhook;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reparte os clientes novos de um webhook entre os atendentes da equipe: vai para o MENOS OCUPADO e fica com ele
 * para sempre. "Ocupado" é a conversa em andamento (ou esperando o cliente) com mensagem na janela de atividade
 * da equipe. Sem limite por atendente: se todos estão cheios, o cliente entra mesmo assim no menos ocupado.
 *
 * A escolha roda sob trava da linha do webhook: clientes que chegam juntos são decididos um de cada vez, e cada
 * um já enxerga os anteriores. É isso que impede uma rajada de cair toda no mesmo atendente.
 */
final class ConversationDistributor
{
    public function __construct(private readonly TeamRoster $roster) {}

    /**
     * Atendente da conversa: o que já foi dado, ou (conversa nova) o menos ocupado entre os que estão no fluxo.
     * Devolve também todos os atendentes da equipe (`pool`): só eles são trocados pelo escolhido no fluxo.
     * Null quando a distribuição não se aplica (desligada, sem webhook, sem atendente disponível).
     *
     * @param  list<string>  $flowAgentIds  atendentes presentes no fluxo que vai rodar
     * @return array{agent: string, pool: list<string>}|null
     */
    public function agentFor(Conversation $conversation, array $flowAgentIds, bool $mayAssign = true): ?array
    {
        if ($conversation->shadow || $conversation->api_client_id === null) {
            return null;
        }
        $webhook = TeamWebhook::query()->where('api_client_id', $conversation->api_client_id)->first();
        if ($webhook === null || ! $webhook->distribution_enabled) {
            return null;
        }

        $pool = $this->teamAgentIds($webhook);
        $existing = ConversationAssignment::query()->where('conversation_id', $conversation->id)->value('agent_id');
        if (is_string($existing)) {
            return ['agent' => $existing, 'pool' => $pool]; // sticky: mesmo pausado, o cliente segue com quem o atendeu
        }
        if (! $mayAssign) {
            return null;
        }

        $agent = DB::transaction(function () use ($webhook, $conversation, $flowAgentIds): ?string {
            // Serializa as escolhas desta equipe.
            $webhook = TeamWebhook::query()->whereKey($webhook->id)->lockForUpdate()->firstOrFail();
            $existing = ConversationAssignment::query()->where('conversation_id', $conversation->id)->value('agent_id');
            if (is_string($existing)) {
                return $existing;
            }

            $candidates = $this->candidates($webhook)->filter(fn (Agent $a) => in_array($a->id, $flowAgentIds, true));
            if ($candidates->isEmpty()) {
                return null;
            }

            $chosen = $this->leastBusy($webhook, $candidates);
            ConversationAssignment::create([
                'team_webhook_id' => $webhook->id,
                'conversation_id' => $conversation->id,
                'agent_id' => $chosen->id,
                'assigned_at' => now(),
            ]);

            return $chosen->id;
        });

        return $agent === null ? null : ['agent' => $agent, 'pool' => $pool];
    }

    /** @return list<string> todos os atendentes da equipe, pausados ou não */
    private function teamAgentIds(TeamWebhook $webhook): array
    {
        $team = $this->roster->find($webhook->supervisor_id);

        return $team === null ? [] : array_values(array_map(strval(...), $team->agents->keys()->all()));
    }

    /**
     * Atendentes da equipe que recebem clientes novos: publicados e não pausados.
     *
     * @return Collection<int, Agent>
     */
    public function candidates(TeamWebhook $webhook): Collection
    {
        $team = $this->roster->find($webhook->supervisor_id);

        return $team === null ? collect() : $team->agents->reject(fn (Agent $a) => in_array($a->id, $webhook->distribution_paused, true))->values();
    }

    /**
     * Conversas ocupando cada atendente agora.
     *
     * @param  list<string>  $agentIds
     * @return array<string, int>
     */
    public function loads(TeamWebhook $webhook, array $agentIds): array
    {
        $loads = array_fill_keys($agentIds, 0);
        $rows = ConversationAssignment::query()
            ->join('conversations', 'conversations.id', '=', 'conversation_assignments.conversation_id')
            ->where('conversation_assignments.team_webhook_id', $webhook->id)
            ->whereIn('conversation_assignments.agent_id', $agentIds)
            ->whereIn('conversations.status', [ConversationStatus::EmAndamento->value, ConversationStatus::AguardandoCliente->value])
            ->whereRaw('greatest(coalesce(conversations.last_inbound_at, conversations.created_at), coalesce(conversations.last_outbound_at, conversations.created_at)) >= ?', [now()->subHours(max(1, $webhook->distribution_window_h))])
            ->groupBy('conversation_assignments.agent_id')
            ->selectRaw('conversation_assignments.agent_id as agent_id, count(*) as total')
            ->get();
        foreach ($rows as $row) {
            $loads[(string) $row->getAttribute('agent_id')] = (int) $row->getAttribute('total');
        }

        return $loads;
    }

    /**
     * Total de clientes que cada atendente já recebeu (para a tela).
     *
     * @param  list<string>  $agentIds
     * @return array<string, int>
     */
    public function totals(TeamWebhook $webhook, array $agentIds): array
    {
        $totals = array_fill_keys($agentIds, 0);
        foreach (ConversationAssignment::query()->where('team_webhook_id', $webhook->id)->whereIn('agent_id', $agentIds)
            ->groupBy('agent_id')->selectRaw('agent_id, count(*) as total')->get() as $row) {
            $totals[(string) $row->getAttribute('agent_id')] = (int) $row->getAttribute('total');
        }

        return $totals;
    }

    /**
     * Menos conversas ocupadas; no empate, quem recebeu cliente há mais tempo (os empates se revezam); depois o nome.
     *
     * @param  Collection<int, Agent>  $candidates
     */
    private function leastBusy(TeamWebhook $webhook, Collection $candidates): Agent
    {
        $ids = array_values(array_map(strval(...), $candidates->pluck('id')->all()));
        $loads = $this->loads($webhook, $ids);
        $last = ConversationAssignment::query()->where('team_webhook_id', $webhook->id)->whereIn('agent_id', $ids)
            ->groupBy('agent_id')->selectRaw('agent_id, max(assigned_at) as at')->pluck('at', 'agent_id');

        return $candidates->sort(fn (Agent $a, Agent $b) => [$loads[$a->id], (string) ($last[$a->id] ?? ''), $a->name] <=> [$loads[$b->id], (string) ($last[$b->id] ?? ''), $b->name])->firstOrFail();
    }
}
