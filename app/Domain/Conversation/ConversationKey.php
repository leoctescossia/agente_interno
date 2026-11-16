<?php

namespace App\Domain\Conversation;

/**
 * Chave da conversa no formato "<conta>:<identificador>" (ex.: conta1:+5584999990000).
 * Identificador opaco dentro do tenant (D-21); só o formato é validado.
 */
final class ConversationKey
{
    public const PATTERN = '/^[a-z0-9_-]{1,64}:[A-Za-z0-9+._-]{1,128}$/';

    public static function isValid(string $key): bool
    {
        return preg_match(self::PATTERN, $key) === 1;
    }
}
