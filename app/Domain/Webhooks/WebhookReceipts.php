<?php

namespace App\Domain\Webhooks;

use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\Models\WebhookReceipt;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Histórico do que cada webhook de equipe recebe. O registro nasce antes de qualquer validação, então
 * tudo que chega com um endereço válido fica guardado, inclusive o que foi recusado ou deu erro.
 */
final class WebhookReceipts
{
    private const MAX_BODY = 200_000;

    private const MAX_RESPONSE = 20_000;

    /** Cabeçalhos que nunca vão para o histórico. */
    private const HIDDEN_HEADERS = ['authorization', 'cookie', 'proxy-authorization', 'x-api-key'];

    public function open(TeamWebhook $webhook, Request $request): WebhookReceipt
    {
        $raw = $request->getContent();
        $json = json_decode($raw, true);
        $messages = is_array($json) && is_array($json['messages'] ?? null) ? count($json['messages']) : 0;
        $contact = is_array($json) && is_scalar($json['contact']['wa_id'] ?? null) ? (string) $json['contact']['wa_id'] : null;

        return WebhookReceipt::create([
            'tenant_id' => $webhook->tenant_id,
            'team_webhook_id' => $webhook->id,
            'received_at' => now(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'user_agent' => self::text($request->userAgent(), 300),
            'headers' => $this->headers($request),
            'body' => self::text($raw, self::MAX_BODY),
            'body_bytes' => strlen($raw),
            'body_truncated' => strlen($raw) > self::MAX_BODY,
            'contact' => self::text($contact, 80),
            'messages_count' => $messages,
        ]);
    }

    /** Sem o fechamento (processo morreu no meio), a linha fica sem resultado: a chamada chegou e não terminou. */
    public function close(WebhookReceipt $receipt, Response $response): void
    {
        $status = $response->getStatusCode();
        $content = (string) $response->getContent();
        $body = $status >= 400 ? json_decode($content, true) : null;
        $ane = $response->headers->get('Ane-Status');

        $receipt->forceFill([
            'http_status' => $status,
            'result' => match (true) {
                $ane !== null => $ane,
                in_array($status, [401, 403, 404, 422, 429], true) => 'rejeitada',
                $status >= 400 => 'erro',
                default => null,
            },
            'error_code' => is_array($body) ? self::text((string) ($body['code'] ?? ''), 60) : null,
            'error_detail' => is_array($body) ? self::text((string) ($body['detail'] ?? $body['title'] ?? ''), 2000) : null,
            'response_body' => self::text($content, self::MAX_RESPONSE),
            'duration_ms' => (int) max(0, $receipt->received_at->diffInMilliseconds(now())),
        ])->saveQuietly();
    }

    /** Apaga o histórico mais antigo que o prazo de retenção. */
    public function purge(int $days): int
    {
        return WebhookReceipt::query()->withoutGlobalScopes()->where('received_at', '<', now()->subDays($days))->delete();
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $out = [];
        foreach ($request->headers->all() as $name => $values) {
            if (in_array(strtolower((string) $name), self::HIDDEN_HEADERS, true)) {
                continue;
            }
            $out[(string) $name] = self::text(implode(', ', array_map('strval', $values)), 500) ?? '';
        }

        return $out;
    }

    private static function text(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        // O Postgres recusa bytes que não são UTF-8 válido: troca por "?" em vez de perder o registro.
        return mb_strcut(mb_convert_encoding($value, 'UTF-8', 'UTF-8'), 0, $max);
    }
}
