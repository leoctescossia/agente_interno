<?php

namespace App\Http\Api\Webhook;

use App\Domain\Conversation\MessageIngestor;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\WebhookReplies;
use App\Domain\Webhooks\WhatsAppSender;
use App\Jobs\SendWhatsAppRepliesJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Entrada do sistema de chats por equipe (D-157): recebe, espera o agente e responde na mesma chamada. */
final class WebhookController
{
    public function __invoke(Request $request, MessageIngestor $ingestor, WebhookReplies $replies, WhatsAppSender $whatsapp): JsonResponse
    {
        /** @var TeamWebhook $webhook */
        $webhook = $request->attributes->get('webhook');
        $payload = ChatPayload::read($request->json()->all(), $webhook);
        $webhook->forceFill(['last_received_at' => now()])->saveQuietly();

        // O webhook espera o agente (até `wait_s`). No FrankenPHP o PHP conta o limite de 30 s em tempo de relógio e mata
        // a chamada no meio da espera, sem resposta e sem fechar o histórico: o limite precisa cobrir a espera.
        set_time_limit($webhook->wait_s + 60);

        $result = null;
        foreach ($payload->messages as $message) {
            $result = $ingestor->ingest($webhook->apiClient, $message, respond: $payload->aiEnabled);
        }
        if ($result !== null) {
            // Por onde alcançar o cliente depois (follow-up) e se uma pessoa assumiu o atendimento.
            Conversation::query()->whereKey($result->message->conversation_id)->update(array_filter([
                'wa_phone_number_id' => $payload->phoneNumberId,
                'wa_contact' => $payload->contactPhone,
            ]) + ['ai_enabled' => $payload->aiEnabled]);
        }
        if ($result === null || ! $payload->aiEnabled) {
            return self::reply($payload->aiEnabled ? 'sem_resposta' : 'ia_desligada', []);
        }

        $message = $replies->wait($result->message, $webhook->wait_s);
        $messages = $replies->claim($message, replay: ! $result->created);
        // Com o envio pela Meta ligado, o texto que antecede a imagem segue na resposta e a imagem, com tudo que vem
        // depois, sai pela Meta logo em seguida (o chat só lê texto, e assim a ordem do agente se mantém).
        $queued = false;
        $cut = array_key_first(array_filter($messages, fn (array $m) => ($m['type'] ?? null) === 'image' && is_string($m['image_url'] ?? null)));
        if ($cut !== null && WhatsAppSender::enabled($webhook, $payload->phoneNumberId, $payload->contactPhone)) {
            try {
                SendWhatsAppRepliesJob::dispatch($webhook->tenant_id, $webhook->id, (string) $payload->phoneNumberId, (string) $payload->contactPhone, array_slice($messages, $cut))
                    ->delay((int) config('ane.webhook.outbound_delay_s'));
                $messages = array_slice($messages, 0, $cut);
                $queued = true;
            } catch (Throwable $e) {
                report($e); // fila fora do ar: tudo segue na resposta, a imagem como link
            }
        }

        return self::reply(match (true) {
            $messages !== [] || $queued => 'respondida',
            WebhookReplies::pending($message) => 'processando',
            default => 'sem_resposta',
        }, $messages);
    }

    /**
     * Formato que o chat já recebia do n8n: `[{"reply": "texto"}]`. Um item só, com as mensagens separadas
     * por linha em branco; imagem vai como link. Sem resposta, lista vazia. O motivo sai no cabeçalho.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    private static function reply(string $status, array $messages): JsonResponse
    {
        $texts = array_filter(array_map(fn (array $m) => trim((string) (($m['type'] ?? null) === 'image' ? $m['image_url'] ?? '' : $m['text'] ?? '')), $messages), fn (string $t) => $t !== '');

        return new JsonResponse($texts === [] ? [] : [['reply' => implode("\n\n", $texts)]],
            200, ['Ane-Status' => $status], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
