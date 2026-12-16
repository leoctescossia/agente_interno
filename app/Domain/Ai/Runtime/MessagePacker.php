<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Conversation\Turn\OutboundMessage;
use App\Domain\Support\Parameters\ParameterSnapshot;

/**
 * Mensagens finais para o cliente: no máximo `saida.max_mensagens` (as excedentes se juntam à última)
 * e um atraso de "digitação" proporcional ao tamanho, dentro de [delay_min, delay_max].
 */
final class MessagePacker
{
    /**
     * @param  list<string>  $texts
     * @return list<OutboundMessage>
     */
    public function pack(array $texts, ParameterSnapshot $params): array
    {
        $texts = array_values(array_filter(array_map('trim', $texts), fn (string $t) => $t !== ''));
        $max = max(1, (int) $params->get('saida.max_mensagens'));
        if (count($texts) > $max) {
            $texts = [...array_slice($texts, 0, $max - 1), implode("\n\n", array_slice($texts, $max - 1))];
        }

        return array_map(function (string $text) use ($params): OutboundMessage {
            $delay = (int) $params->get('saida.delay_base_ms') + mb_strlen($text) * (int) $params->get('saida.ms_por_caractere');
            $delay = max((int) $params->get('saida.delay_min_ms'), min((int) $params->get('saida.delay_max_ms'), $delay));

            return new OutboundMessage($text, $delay);
        }, $texts);
    }
}
