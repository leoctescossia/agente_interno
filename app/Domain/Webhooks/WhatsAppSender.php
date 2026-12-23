<?php

namespace App\Domain\Webhooks;

use App\Domain\Webhooks\Models\TeamWebhook;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Envia ao cliente pela API oficial da Meta, como o n8n fazia: primeiro o envio ao WhatsApp, depois o aviso ao
 * agregador de chats para a mensagem aparecer na conversa. A resposta do webhook só leva texto corrido, então
 * a imagem do agente (ex.: exemplo de fatura) e o que vem depois dela saem por aqui, na ordem certa.
 */
final class WhatsAppSender
{
    private const GRAPH = 'https://graph.facebook.com/v21.0';

    public static function enabled(TeamWebhook $webhook, ?string $phoneNumberId, ?string $to): bool
    {
        return $webhook->send_images && $webhook->meta_token !== null && $phoneNumberId !== null && $to !== null;
    }

    /**
     * @param  array<string, mixed>  $message  item da resposta do agente: `type` text com `text`, ou image com `image_url`;
     *                                         ou template (modelo aprovado) com `name`, `language` e `variable`
     * @return bool false quando a Meta recusou (o motivo vai para o log, sem o token)
     */
    public function send(TeamWebhook $webhook, string $phoneNumberId, string $to, array $message): bool
    {
        $image = ($message['type'] ?? null) === 'image';
        $template = ($message['type'] ?? null) === 'template';
        $content = trim((string) match (true) {
            $image => $message['image_url'] ?? '',
            $template => $message['name'] ?? '',
            default => $message['text'] ?? '',
        });
        if ($content === '' || $webhook->meta_token === null) {
            return false;
        }

        try {
            $response = Http::withToken($webhook->meta_token)->timeout(15)->acceptJson()->post(self::GRAPH."/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $to,
                ...match (true) {
                    $image => ['type' => 'image', 'image' => ['link' => $content]],
                    $template => ['type' => 'template', 'template' => [
                        'name' => $content,
                        'language' => ['code' => (string) ($message['language'] ?? 'pt_BR')],
                        ...(($message['variable'] ?? null) !== null ? ['components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $message['variable']]]]]] : []),
                    ]],
                    default => ['type' => 'text', 'text' => ['body' => $content, 'preview_url' => false]],
                },
            ]);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        if (! $response->successful()) {
            // O corpo da Meta explica (token vencido, janela de 24 h fechada...).
            report(new \RuntimeException('Meta recusou a mensagem ('.$response->status().'): '.mb_substr($response->body(), 0, 500)));

            return false;
        }

        $this->log($webhook, $phoneNumberId, $to, $image, $template ? trim('[modelo aprovado: '.$content.'] '.($message['variable'] ?? '')) : $content, $response->json('messages.0.id'));

        return true;
    }

    /** Avisa o agregador (sem autenticação); se ele falhar a mensagem já foi entregue, então só registra o erro. */
    private function log(TeamWebhook $webhook, string $phoneNumberId, string $to, bool $image, string $content, mixed $wamid): void
    {
        if ($webhook->outbound_log_url === null || $webhook->outbound_log_url === '') {
            return;
        }

        try {
            Http::timeout(10)->acceptJson()->post($webhook->outbound_log_url, [
                'phone_number_id' => $phoneNumberId,
                'to' => $to,
                'wamid' => is_string($wamid) ? $wamid : null,
                'type' => $image ? 'image' : 'text',
                ...($image ? ['media_link' => $content] : ['body' => $content]),
                'sent_by' => $webhook->outbound_sent_by,
            ])->throw();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
