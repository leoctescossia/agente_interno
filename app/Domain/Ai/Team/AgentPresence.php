<?php

namespace App\Domain\Ai\Team;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Quem está com o modelo trabalhando AGORA (para o escritório, D-149). O ChatGateway marca no começo de
 * cada chamada e, no fim, deixa a marca expirar em poucos segundos: assim duas chamadas seguidas não
 * piscam e uma chamada que morreu no meio some sozinha. É só para a tela: falha no cache não afeta nada.
 */
final class AgentPresence
{
    private const MAX_S = 180;

    private const LINGER_S = 4;

    public static function start(string $tenantId, string $purpose, ?string $conversationId = null): void
    {
        self::put($tenantId, $purpose, $conversationId, self::MAX_S);
    }

    public static function end(string $tenantId, string $purpose, ?string $conversationId = null): void
    {
        self::put($tenantId, $purpose, $conversationId, self::LINGER_S);
    }

    /** @return array{doing: string, conversation: string|null}|null */
    public static function of(string $tenantId, string $agentKey): ?array
    {
        $value = rescue(fn () => Cache::get(self::key($tenantId, $agentKey)), null, false);

        return is_array($value) ? ['doing' => (string) ($value['doing'] ?? ''), 'conversation' => isset($value['conversation']) ? (string) $value['conversation'] : null] : null;
    }

    /** Finalidades no formato `papel:chave` (agente:eduardo, supervisao:wendson, gestao:jose, reuniao:wendson). */
    private static function put(string $tenantId, string $purpose, ?string $conversationId, int $ttl): void
    {
        [$doing, $key] = [...explode(':', $purpose, 2), ''];
        if ($key === '' || ! in_array($doing, ['agente', 'supervisao', 'gestao', 'reuniao'], true)) {
            return;
        }
        try {
            Cache::put(self::key($tenantId, $key), ['doing' => $doing, 'conversation' => $conversationId], $ttl);
        } catch (Throwable) {
            // sem presença na tela; a chamada segue normal
        }
    }

    private static function key(string $tenantId, string $agentKey): string
    {
        return "ane:presenca:$tenantId:$agentKey";
    }
}
