<?php

namespace App\Domain\Conversation;

/**
 * Hash canônico do payload de entrada, usado para decidir se um reenvio com o mesmo
 * message_id é o MESMO pedido (devolve o recurso) ou um conflito (409).
 *
 * Ignora campos voláteis que o chamador pode regenerar ao reenviar: URL temporária e expiração dos anexos.
 */
final class PayloadHasher
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $fileHashes  attachment id => sha256 do arquivo enviado por multipart
     */
    public static function hash(array $payload, array $fileHashes = []): string
    {
        $attachments = [];
        foreach ($payload['attachments'] ?? [] as $attachment) {
            unset($attachment['url'], $attachment['fallback_url'], $attachment['expires_at']);
            if (isset($fileHashes[$attachment['id'] ?? ''])) {
                $attachment['sha256'] = $fileHashes[$attachment['id']];
            }
            $attachments[] = $attachment;
        }
        $payload['attachments'] = $attachments;
        $payload['author'] ??= 'cliente';
        $payload['shadow'] = (bool) ($payload['shadow'] ?? false);

        return hash('sha256', (string) json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
