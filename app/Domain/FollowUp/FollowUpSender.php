<?php

namespace App\Domain\FollowUp;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\WhatsAppSender;

/** Faz um contato: confere de novo se ainda cabe, escreve, envia e registra. */
final class FollowUpSender
{
    public function __construct(private readonly FollowUpWriter $writer, private readonly WhatsAppSender $whatsapp) {}

    /** A Meta só aceita texto livre até 24 h depois da última mensagem do cliente (margem de 1 h). */
    public static function windowOpen(Conversation $conversation): bool
    {
        return $conversation->last_inbound_at !== null && $conversation->last_inbound_at->gt(now()->subHours(23));
    }

    public static function canReach(FollowUpSettings $settings, int $step, Conversation $conversation): bool
    {
        return self::windowOpen($conversation) || ($settings->templates[$step] ?? '') !== '';
    }

    public function send(FollowUp $followUp): void
    {
        $webhook = TeamWebhook::query()->find($followUp->team_webhook_id);
        $conversation = Conversation::query()->with('stateRecord')->find($followUp->conversation_id);
        if ($webhook === null || $conversation === null || $followUp->status !== FollowUp::ACTIVE || ! $webhook->enabled) {
            return;
        }
        $settings = FollowUpSettings::from($webhook->follow_up);
        if (! $settings->enabled || ! $settings->isOpen(now()) || $webhook->meta_token === null || $followUp->step >= count($settings->days)) {
            return;
        }
        if (! $conversation->ai_enabled || in_array($conversation->stateRecord?->etapa, $settings->skipStages, true)
            || ! in_array($conversation->status, [ConversationStatus::EmAndamento, ConversationStatus::AguardandoCliente], true)) {
            $this->stop($followUp, 'O cliente não é mais um lead em aberto (etapa, situação ou atendimento humano).');

            return;
        }
        // Respondeu depois do despacho, ou já saiu um contato: ainda não venceu.
        if ($conversation->last_inbound_at === null || $settings->dueAt($followUp->step, $conversation->last_inbound_at, $followUp->last_contact_at)->isFuture()
            || ! self::canReach($settings, $followUp->step, $conversation)) {
            return;
        }
        $agent = Agent::query()->active()->whereNotNull('published_version_id')->find($followUp->agent_id);
        if ($agent === null) {
            return;
        }

        $free = self::windowOpen($conversation);
        $template = $free ? '' : $settings->templates[$followUp->step];
        $text = '';
        if ($free || $settings->templateVariable) {
            $written = $this->writer->write($agent, $conversation, $followUp, $settings);
            if (! $written['send']) {
                $this->stop($followUp, 'O agente decidiu não insistir: '.$written['reason']);

                return;
            }
            $text = $written['text'];
        }

        // O contato é gasto ANTES do envio: uma queda no meio nunca vira mensagem repetida para o cliente.
        $followUp->step++;
        $followUp->last_contact_at = now();
        $followUp->status = $followUp->step >= count($settings->days) ? FollowUp::DONE : FollowUp::ACTIVE;
        $followUp->save();

        $message = $free ? ['type' => 'text', 'text' => $text] : ['type' => 'template', 'name' => $template, 'language' => $settings->templateLanguage,
            // A Meta não aceita quebra de linha em variável de modelo.
            'variable' => $settings->templateVariable ? trim((string) preg_replace('/\s+/', ' ', $text)) : null];
        $shown = $free ? $text : trim("[modelo aprovado: $template] $text");

        if (! $this->whatsapp->send($webhook, (string) $conversation->wa_phone_number_id, (string) $conversation->wa_contact, $message)) {
            $followUp->record('falhou', $shown);
            $followUp->note = 'A Meta recusou o envio; o motivo está no log do servidor.';
            $followUp->save();

            return;
        }

        Message::create(['conversation_id' => $conversation->id, 'direction' => Message::DIRECTION_OUT, 'role' => 'ane', 'content' => $shown, 'received_at' => now()]);
        $conversation->forceFill(['last_outbound_at' => now(), 'status' => ConversationStatus::AguardandoCliente])->save();
        $followUp->sent++;
        $followUp->note = null;
        $followUp->record('enviado', $shown);
        $followUp->save();
    }

    private function stop(FollowUp $followUp, string $note): void
    {
        $followUp->status = FollowUp::STOPPED;
        $followUp->note = mb_substr($note, 0, 500);
        $followUp->record('parado', $note);
        $followUp->save();
    }
}
