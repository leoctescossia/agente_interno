<?php

namespace App\Domain\Delivery;

use App\Domain\Delivery\Callback\CallbackSigner;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\Models\DeliveryAttempt;
use App\Domain\Support\ConversationLock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Envia uma entrega por callback HTTP assinado. At-least-once, com ordem por conversa:
 * a entrega n+1 espera a n (até order_block_timeout_s), para o cliente final não receber respostas fora de ordem.
 */
final class DeliveryDispatcher
{
    public function __construct(private readonly ConversationLock $lock) {}

    /**
     * Tenta enviar. Devolve em quantos segundos tentar de novo, ou null se não há mais nada a fazer.
     */
    public function attempt(string $deliveryId): ?int
    {
        $delivery = Delivery::query()->find($deliveryId);
        if ($delivery === null || ! $delivery->status->isOutstanding()) {
            return null;
        }

        if ($delivery->status === DeliveryStatus::Failed && $delivery->next_attempt_at?->isFuture()) {
            return max(1, (int) ceil(now()->diffInSeconds($delivery->next_attempt_at)));
        }

        if ($this->hasEarlierOutstanding($delivery)) {
            return (int) config('ane.delivery.order_wait_retry_s');
        }

        $held = $this->lock->acquire('delivery:'.$delivery->conversation_id, $delivery->id, (int) config('ane.delivery.timeout_s') + 20);
        if ($held === null) {
            return (int) config('ane.delivery.order_wait_retry_s');
        }

        try {
            $delivery->refresh();
            if (! $delivery->status->isOutstanding()) {
                return null;
            }

            return $this->send($delivery);
        } finally {
            $held->release();
        }
    }

    private function hasEarlierOutstanding(Delivery $delivery): bool
    {
        return Delivery::query()
            ->where('conversation_id', $delivery->conversation_id)
            ->where('delivery_seq', '<', $delivery->delivery_seq)
            ->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Failed])
            ->where('created_at', '>', now()->subSeconds((int) config('ane.delivery.order_block_timeout_s')))
            ->exists();
    }

    private function send(Delivery $delivery): ?int
    {
        $client = $delivery->apiClient;
        if ($client === null || $client->callback_url === null) {
            $delivery->update(['status' => DeliveryStatus::Skipped]);

            return null;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();
        $started = hrtime(true);
        $status = null;
        $error = null;
        $excerpt = null;

        try {
            $response = Http::timeout((int) config('ane.delivery.timeout_s'))
                ->connectTimeout(5)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders([
                    'Ane-Signature' => CallbackSigner::header($client->callback_secrets ?? [], $timestamp, $body),
                    'Ane-Delivery-Id' => $delivery->id,
                    'Ane-Event' => $delivery->event,
                    'Ane-Delivery-Seq' => (string) $delivery->delivery_seq,
                    'User-Agent' => 'Ane-Nucleo/1.0',
                ])
                ->withBody($body, 'application/json')
                ->post($client->callback_url);

            $status = $response->status();
            $excerpt = Str::limit($response->body(), (int) config('ane.delivery.response_excerpt_bytes'), '');
            if (! $response->successful()) {
                $error = 'http_'.$status;
            }
        } catch (ConnectionException $e) {
            $error = 'conexao: '.$e->getMessage();
        }

        DeliveryAttempt::create([
            'delivery_id' => $delivery->id,
            'http_status' => $status,
            'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'error' => $error,
            'response_excerpt' => $excerpt,
        ]);

        $attempts = $delivery->attempts + 1;

        if ($error === null) {
            $delivery->update([
                'status' => DeliveryStatus::Delivered, 'attempts' => $attempts, 'delivered_at' => now(),
                'last_http_status' => $status, 'last_error' => null, 'next_attempt_at' => null,
            ]);

            return null;
        }

        /** @var list<int> $backoff */
        $backoff = config('ane.delivery.backoff_s');
        $dead = $attempts > count($backoff);
        $delay = $dead ? null : $backoff[$attempts - 1];

        $delivery->update([
            'status' => $dead ? DeliveryStatus::Dead : DeliveryStatus::Failed,
            'attempts' => $attempts,
            'last_http_status' => $status,
            'last_error' => $error,
            'next_attempt_at' => $delay !== null ? now()->addSeconds($delay) : null,
        ]);

        Log::warning('entrega.falhou', ['delivery_id' => $delivery->id, 'tentativa' => $attempts, 'erro' => $error, 'morta' => $dead]);

        return $delay;
    }
}
