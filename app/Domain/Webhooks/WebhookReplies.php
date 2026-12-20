<?php

namespace App\Domain\Webhooks;

use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use Illuminate\Support\Facades\DB;

/**
 * Resposta na própria chamada do webhook (D-157): espera o turno e entrega cada resposta uma vez só.
 *
 * As entregas do webhook nascem `skipped` (não há callback) e viram `delivered` quando saem numa chamada.
 * Assim, mensagens juntadas no mesmo turno não repetem a resposta, e uma resposta que passou do tempo
 * de espera sai na chamada seguinte da conversa.
 */
final class WebhookReplies
{
    /** Resposta mais velha que isso não faz mais sentido para o cliente. */
    private const LATE_HOURS = 24;

    public function wait(Message $message, int $seconds): Message
    {
        $deadline = microtime(true) + $seconds;
        while (self::pending($message) && microtime(true) < $deadline) {
            usleep((int) config('ane.wait.poll_ms') * 1000);
            $message->refresh();
        }

        return $message;
    }

    public static function pending(Message $message): bool
    {
        return in_array($message->status, [MessageStatus::Queued, MessageStatus::Processing], true);
    }

    /**
     * @param  bool  $replay  o chat reenviou a mesma mensagem (não recebeu a resposta): devolve de novo a do turno dela
     * @return list<array<string, mixed>>
     */
    public function claim(Message $message, bool $replay): array
    {
        $deliveries = DB::transaction(function () use ($message, $replay) {
            $found = Delivery::query()->where('conversation_id', $message->conversation_id)->where('event', Delivery::EVENT_RESPONSE_READY)
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('status', DeliveryStatus::Skipped)->where('created_at', '>', now()->subHours(self::LATE_HOURS)))
                    ->when($replay && $message->turn_id !== null, fn ($q) => $q->orWhere('turn_id', $message->turn_id)))
                ->orderBy('delivery_seq')->lockForUpdate()->get();
            foreach ($found->where('status', DeliveryStatus::Skipped) as $delivery) {
                $delivery->update(['status' => DeliveryStatus::Delivered, 'delivered_at' => now()]);
            }

            return $found;
        });

        $messages = [];
        foreach ($deliveries as $delivery) {
            foreach ($delivery->payload['messages'] ?? [] as $part) {
                $messages[] = [...$part, 'seq' => count($messages) + 1];
            }
        }

        return $messages;
    }
}
