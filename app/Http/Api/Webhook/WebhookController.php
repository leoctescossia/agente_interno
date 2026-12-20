<?php

namespace App\Http\Api\Webhook;

use App\Domain\Conversation\MessageIngestor;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\WebhookReplies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Entrada do sistema de chats por equipe (D-157): recebe, espera o agente e responde na mesma chamada. */
final class WebhookController
{
    public function __invoke(Request $request, MessageIngestor $ingestor, WebhookReplies $replies): JsonResponse
    {
        /** @var TeamWebhook $webhook */
        $webhook = $request->attributes->get('webhook');
        $payload = ChatPayload::read($request->json()->all(), $webhook);
        $webhook->forceFill(['last_received_at' => now()])->saveQuietly();

        $result = null;
        foreach ($payload->messages as $message) {
            $result = $ingestor->ingest($webhook->apiClient, $message, respond: $payload->aiEnabled);
        }
        if ($result === null || ! $payload->aiEnabled) {
            return self::reply($payload->aiEnabled ? 'sem_resposta' : 'ia_desligada', []);
        }

        $message = $replies->wait($result->message, $webhook->wait_s);
        $messages = $replies->claim($message, replay: ! $result->created);

        return self::reply(match (true) {
            $messages !== [] => 'respondida',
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
