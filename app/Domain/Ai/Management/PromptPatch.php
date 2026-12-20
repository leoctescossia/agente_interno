<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Supervision\PromptLocks;
use InvalidArgumentException;

/**
 * Troca de trechos de um prompt, proposta por um supervisor e aprovada por uma pessoa (D-152). Guardar os
 * trechos, e não só o texto final, deixa a proposta valer mesmo que outra parte do prompt mude antes da aprovação.
 */
final class PromptPatch
{
    public const MIN_BEFORE = 15;

    /**
     * @param  list<array{trecho_atual: string, trecho_novo: string}>  $edits
     *
     * @throws InvalidArgumentException com o motivo, quando um trecho não pode ser trocado
     */
    public static function apply(string $prompt, array $edits): string
    {
        foreach ($edits as $i => $edit) {
            [$before, $after] = [trim($edit['trecho_atual']), trim($edit['trecho_novo'])];
            $name = 'O trecho '.($i + 1);
            if (mb_strlen($before) < self::MIN_BEFORE) {
                throw new InvalidArgumentException("$name é curto demais: copie a frase ou o parágrafo inteiro.");
            }
            if ($before === $after) {
                throw new InvalidArgumentException("$name ficou igual ao atual.");
            }
            if (PromptLocks::hasMarker($before) || PromptLocks::hasMarker($after)) {
                throw new InvalidArgumentException("$name não pode incluir as marcações de trecho fixo.");
            }
            $count = substr_count($prompt, $before);
            if ($count !== 1) {
                throw new InvalidArgumentException($count === 0 ? "$name não existe no prompt atual: copie literalmente." : "$name aparece mais de uma vez no prompt: copie um trecho maior.");
            }
            $prompt = str_replace($before, $after, $prompt);
        }

        return $prompt;
    }

    /**
     * Os trechos guardados numa proposta, ou null se ela traz o prompt inteiro.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{trecho_atual: string, trecho_novo: string}>|null
     */
    public static function editsOf(array $payload): ?array
    {
        if (! is_array($payload['trechos'] ?? null)) {
            return null;
        }

        return array_values(array_map(fn (array $t) => ['trecho_atual' => (string) ($t['trecho_atual'] ?? ''), 'trecho_novo' => (string) ($t['trecho_novo'] ?? '')], $payload['trechos']));
    }

    /** @param list<array{trecho_atual: string, trecho_novo: string}> $edits */
    public static function touchesLocked(string $prompt, array $edits): bool
    {
        foreach ($edits as $edit) {
            $before = trim($edit['trecho_atual']);
            $start = strpos($prompt, $before);
            if ($start !== false && PromptLocks::touches($prompt, $start, $start + strlen($before))) {
                return true;
            }
        }

        return false;
    }
}
