<?php

namespace App\Domain\Bitrix;

/**
 * Webhook de entrada do Bitrix24, do .env (`ANE_BITRIX_WEBHOOK_URL`). É um segredo: quem tem o endereço mexe
 * no CRM. Não vai para o banco, para a tela nem para os logs.
 */
final class BitrixWebhook
{
    /** Só o Bitrix24 na nuvem: o servidor nunca chama outro endereço. */
    private const PATTERN = '#^https://([a-z0-9-]+\.bitrix24\.[a-z]{2,6}(?:\.[a-z]{2})?)/rest/(\d+)/[A-Za-z0-9]+/?$#';

    /** Endereço com a barra no fim; null se faltar ou não for um webhook do Bitrix24. */
    public static function url(): ?string
    {
        return self::parts() !== null ? rtrim(trim((string) config('ane.bitrix.webhook_url')), '/').'/' : null;
    }

    public static function host(): ?string
    {
        return self::parts()[1] ?? null;
    }

    /** Dono do webhook: aparece como "Criado por" no Bitrix. */
    public static function userId(): ?int
    {
        $parts = self::parts();

        return $parts !== null ? (int) $parts[2] : null;
    }

    /** @return array{string, string, string}|null */
    private static function parts(): ?array
    {
        return preg_match(self::PATTERN, trim((string) config('ane.bitrix.webhook_url')), $m) === 1 ? [$m[0], $m[1], $m[2]] : null;
    }
}
