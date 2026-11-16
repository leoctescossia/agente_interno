<?php

namespace App\Domain\Flow\Templates;

use App\Domain\Conversation\Turn\OutboundMessage;
use App\Domain\Flow\ParameterSnapshot;

/**
 * Empacotamento final (RESPOSTAS_E_ANALISES §A.7): no máximo saida.max_mensagens mensagens
 * (vizinhas unidas a partir do fim) e um delay sugerido proporcional ao tamanho.
 */
final class MessagePacker
{
    /**
     * @param  list<string>  $texts
     * @return list<OutboundMessage>
     */
    public function pack(array $texts, ParameterSnapshot $params): array
    {
        $texts = array_values(array_filter(array_map('trim', $texts), fn ($t) => $t !== ''));
        $max = max(1, (int) $params->get('saida.max_mensagens'));

        while (count($texts) > $max) {
            $last = array_pop($texts);
            $texts[count($texts) - 1] .= "\n\n".$last;
        }

        return array_map(fn (string $text) => new OutboundMessage($text, $this->delay($text, $params)), $texts);
    }

    private function delay(string $text, ParameterSnapshot $params): int
    {
        $delay = (int) $params->get('saida.delay_base_ms') + mb_strlen($text) * (int) $params->get('saida.ms_por_caractere');

        return max((int) $params->get('saida.delay_min_ms'), min((int) $params->get('saida.delay_max_ms'), $delay));
    }
}
