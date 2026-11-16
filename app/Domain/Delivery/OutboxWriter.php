<?php

namespace App\Domain\Delivery;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Jobs\DeliverJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Transactional outbox: grava a entrega na MESMA transação do estado. O envio acontece
 * só depois do commit (DeliverJob), e o DeliverySweeper cobre o caso de a fila estar fora.
 */
final class OutboxWriter
{
    /**
     * Deve ser chamado dentro de uma transação, com a conversa travada (FOR UPDATE).
     *
     * @param  array<string, mixed>  $body  corpo do evento sem os campos de envelope
     */
    public function write(Conversation $conversation, string $event, array $body, ?Turn $turn, bool $shadow): Delivery
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('OutboxWriter::write exige transação aberta.');
        }

        $conversation->last_delivery_seq++;
        $conversation->save();

        $id = (string) Str::uuid7();
        $payload = [
            'event' => $event,
            'delivery_id' => $id,
            'delivery_seq' => $conversation->last_delivery_seq,
            'conversation_key' => $conversation->conversation_key,
            ...$body,
            'shadow' => $shadow,
            'created_at' => now()->toIso8601ZuluString('millisecond'),
        ];

        $client = $conversation->apiClient;
        $status = match (true) {
            $shadow => DeliveryStatus::ShadowSuppressed,
            $client === null || $client->callback_url === null => DeliveryStatus::Skipped,
            default => DeliveryStatus::Pending,
        };

        $delivery = (new Delivery)->forceFill(['id' => $id])->fill([
            'conversation_id' => $conversation->id,
            'turn_id' => $turn?->id,
            'api_client_id' => $conversation->api_client_id,
            'delivery_seq' => $conversation->last_delivery_seq,
            'event' => $event,
            'payload' => $payload,
            'status' => $status,
        ]);
        $delivery->save();

        if ($status === DeliveryStatus::Pending) {
            DB::afterCommit(fn () => self::dispatch($delivery));
        }

        return $delivery;
    }

    public static function dispatch(Delivery $delivery, ?int $delaySeconds = null): void
    {
        try {
            DeliverJob::dispatch($delivery->tenant_id, $delivery->id)->delay($delaySeconds);
        } catch (Throwable $e) {
            Log::warning('entrega.falha_ao_enfileirar', ['delivery_id' => $delivery->id, 'erro' => $e->getMessage()]);
        }
    }
}
