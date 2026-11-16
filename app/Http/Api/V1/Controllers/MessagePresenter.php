<?php

namespace App\Http\Api\V1\Controllers;

use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Delivery\Models\Delivery;

/** Representação pública de uma mensagem de entrada (schema Message do openapi.yaml). */
final class MessagePresenter
{
    /** @return array<string, mixed> */
    public static function present(Message $message): array
    {
        $message->loadMissing('conversation', 'attachments');

        $response = null;
        if ($message->turn_id !== null) {
            $delivery = Delivery::query()->where('turn_id', $message->turn_id)
                ->where('event', Delivery::EVENT_RESPONSE_READY)->first();
            $response = $delivery?->payload;
        }

        return [
            'id' => $message->id,
            'message_id' => $message->external_message_id,
            'conversation_key' => $message->conversation->conversation_key,
            'seq' => $message->seq,
            'status' => $message->status?->value,
            'turn_id' => $message->turn_id,
            'received_at' => $message->received_at->toIso8601ZuluString('millisecond'),
            'attachments' => $message->attachments->map(fn (MessageAttachment $a) => [
                'id' => $a->external_id,
                'status' => $a->status,
                'problem' => $a->problem,
            ])->values()->all(),
            'response' => $response,
        ];
    }
}
