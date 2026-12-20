<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\FlowImages;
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
        // Imagens do fluxo (tokens) não contam no limite e não se juntam a textos; os textos excedentes
        // se juntam ao último texto permitido.
        $max = max(1, (int) $params->get('saida.max_mensagens'));
        $out = [];
        $textCount = 0;
        $lastText = null;
        foreach ($texts as $text) {
            if (FlowImages::fromToken($text) !== null) {
                $out[] = $text;
            } elseif (++$textCount <= $max) {
                $out[] = $text;
                $lastText = array_key_last($out);
            } else {
                $out[(int) $lastText] .= "\n\n".$text;
            }
        }

        return array_values(array_map(function (string $text) use ($params): OutboundMessage {
            $image = FlowImages::fromToken($text);
            if ($image !== null) {
                return new OutboundMessage('', (int) $params->get('saida.delay_min_ms'), $image);
            }
            $delay = (int) $params->get('saida.delay_base_ms') + mb_strlen($text) * (int) $params->get('saida.ms_por_caractere');
            $delay = max((int) $params->get('saida.delay_min_ms'), min((int) $params->get('saida.delay_max_ms'), $delay));

            return new OutboundMessage($text, $delay);
        }, $out));
    }
}
