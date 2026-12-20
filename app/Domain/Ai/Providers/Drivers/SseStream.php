<?php

namespace App\Domain\Ai\Providers\Drivers;

use App\Domain\Llm\LlmException;
use Generator;
use Psr\Http\Message\StreamInterface;

/** Leitor de Server-Sent Events (APIs compatíveis com OpenAI). */
final class SseStream
{
    /**
     * @param  float|null  $deadline  instante (microtime) depois do qual a leitura é abandonada
     * @return Generator<int, array{event: string|null, data: string}>
     *
     * @throws LlmException
     */
    public static function events(StreamInterface $body, ?float $deadline = null): Generator
    {
        $buffer = '';
        $event = null;
        $data = [];

        while (! $body->eof()) {
            if ($deadline !== null && microtime(true) > $deadline) {
                throw new LlmException('Tempo esgotado para esta chamada ao modelo.', retryable: false);
            }
            $chunk = $body->read(8192);
            if ($chunk === '') {
                continue;
            }
            $buffer .= $chunk;

            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $pos), "\r");
                $buffer = substr($buffer, $pos + 1);

                if ($line === '') {
                    if ($data !== []) {
                        yield ['event' => $event, 'data' => implode("\n", $data)];
                    }
                    $event = null;
                    $data = [];

                    continue;
                }
                if (str_starts_with($line, ':')) {
                    continue; // comentário (keep-alive do OpenRouter)
                }
                [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
                $value = ltrim($value, ' ');
                if ($field === 'event') {
                    $event = $value;
                } elseif ($field === 'data') {
                    $data[] = $value;
                }
            }
        }

        $line = rtrim($buffer, "\r\n");
        if (str_starts_with($line, 'data:')) {
            $data[] = ltrim(substr($line, 5), ' ');
        }
        if ($data !== []) {
            yield ['event' => $event, 'data' => implode("\n", $data)];
        }
    }
}
