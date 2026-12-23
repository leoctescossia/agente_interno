<?php

namespace App\Domain\FollowUp;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\Models\WebhookReceipt;
use App\Jobs\SendFollowUpJob;

/** Periodicamente: coloca os leads parados na sequência e despacha os contatos vencidos. */
final class FollowUpPlanner
{
    /** Devolve quantos contatos foram despachados neste tenant. */
    public function tick(): int
    {
        $dispatched = 0;
        foreach (TeamWebhook::query()->where('enabled', true)->whereNotNull('follow_up')->get() as $webhook) {
            $settings = FollowUpSettings::from($webhook->follow_up);
            if (! $settings->enabled || $settings->agentId === null || $webhook->meta_token === null || ! $settings->isOpen(now())) {
                continue;
            }
            $this->enroll($webhook, $settings);
            $dispatched += $this->dispatch($webhook, $settings, (int) config('ane.follow_up.per_run'));
        }

        return $dispatched;
    }

    private function enroll(TeamWebhook $webhook, FollowUpSettings $settings): void
    {
        $leads = Conversation::query()->with('stateRecord')
            ->where('api_client_id', $webhook->api_client_id)->where('shadow', false)->where('ai_enabled', true)
            ->whereIn('status', [ConversationStatus::EmAndamento->value, ConversationStatus::AguardandoCliente->value])
            ->where('last_inbound_at', '<=', now()->subDays($settings->days[0]))
            ->where('last_inbound_at', '>=', now()->subDays($settings->lookbackDays))
            ->whereNotIn('id', FollowUp::query()->select('conversation_id'))
            ->orderByDesc('last_inbound_at')->limit(200)->get();

        foreach ($leads as $conversation) {
            if (in_array($conversation->stateRecord?->etapa, $settings->skipStages, true) || ! $this->hasChannel($webhook, $conversation)) {
                continue;
            }
            FollowUp::create(['team_webhook_id' => $webhook->id, 'conversation_id' => $conversation->id, 'agent_id' => $settings->agentId]);
        }
    }

    /** Conversa anterior a esta função não tem o canal gravado: sai do histórico de recebimento do webhook. */
    private function hasChannel(TeamWebhook $webhook, Conversation $conversation): bool
    {
        if ($conversation->wa_contact !== null && $conversation->wa_phone_number_id !== null) {
            return true;
        }
        $contact = substr((string) strrchr($conversation->conversation_key, '-'), 1);
        if (preg_match('/^[0-9]{6,20}$/', $contact) !== 1) {
            return false;
        }
        $receipt = WebhookReceipt::query()->where('team_webhook_id', $webhook->id)->whereIn('contact', [$contact, '+'.$contact])->latest('received_at')->first();
        $body = json_decode((string) $receipt?->body, true);
        $number = $body['number']['phone_number_id'] ?? null;
        if (! is_scalar($number) || ($body['contact']['ai_enabled'] ?? true) === false) {
            return false;
        }
        $conversation->forceFill(['wa_contact' => $contact, 'wa_phone_number_id' => (string) $number])->saveQuietly();

        return true;
    }

    private function dispatch(TeamWebhook $webhook, FollowUpSettings $settings, int $limit): int
    {
        $count = 0;
        $active = FollowUp::query()->where('team_webhook_id', $webhook->id)->where('status', FollowUp::ACTIVE)->orderBy('updated_at')->get();
        $conversations = Conversation::query()->whereIn('id', $active->pluck('conversation_id'))->get()->keyBy('id');
        foreach ($active as $followUp) {
            $conversation = $conversations->get($followUp->conversation_id);
            if ($conversation === null || $conversation->last_inbound_at === null || $followUp->step >= count($settings->days)
                || $settings->dueAt($followUp->step, $conversation->last_inbound_at, $followUp->last_contact_at)->isFuture()) {
                continue;
            }
            if (! FollowUpSender::canReach($settings, $followUp->step, $conversation)) {
                // Aparece na tela; updated_at não muda a cada ciclo porque a nota é a mesma.
                $followUp->update(['note' => 'Esperando: passou das 24 h e não há modelo aprovado para o contato '.($followUp->step + 1).'.']);

                continue;
            }
            SendFollowUpJob::dispatch($followUp->tenant_id, $followUp->id);
            if (++$count >= $limit) {
                break;
            }
        }

        return $count;
    }
}
