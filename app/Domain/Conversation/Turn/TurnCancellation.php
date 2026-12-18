<?php

namespace App\Domain\Conversation\Turn;

use Illuminate\Support\Facades\Cache;

/**
 * Pedido de parada vindo do painel (botão "parar" das conversas de teste). O motor confere entre
 * um passo e outro do fluxo; a chamada ao modelo já em andamento termina, mas nada mais roda e a
 * resposta não é entregue. Vale também para a conversa direta com o agente (por id do pedido).
 */
final class TurnCancellation
{
    private const TTL_S = 900;

    public static function request(string $id): void
    {
        Cache::put(self::key($id), true, self::TTL_S);
    }

    public static function requested(string $id): bool
    {
        return Cache::has(self::key($id));
    }

    private static function key(string $id): string
    {
        return 'ane:parar:'.$id;
    }
}
