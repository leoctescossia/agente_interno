<?php

namespace App\Domain\Knowledge;

/**
 * Divide o documento em trechos de ~N caracteres por parágrafo, com sobreposição, mantendo
 * o título do documento e o último cabeçalho como contexto de cada trecho.
 */
final class Chunker
{
    /** @return list<array{content: string, heading: string|null}> */
    public function split(string $title, string $text): array
    {
        $max = (int) config('ane.knowledge.chunk_chars');
        $overlap = (int) config('ane.knowledge.overlap_chars');
        $paragraphs = preg_split('/\n\s*\n/u', str_replace("\r\n", "\n", trim($text))) ?: [];

        $chunks = [];
        $current = '';
        $heading = null;
        $currentHeading = null;

        $flush = function (?string $section) use (&$chunks, &$current, $title, $overlap): void {
            if (trim($current) === '') {
                return;
            }
            $prefix = $title.($section !== null ? ' — '.$section : '');
            $chunks[] = ['content' => $prefix."\n\n".trim($current), 'heading' => $section];
            $current = mb_strlen($current) > $overlap ? mb_substr($current, -$overlap) : '';
            $current = ltrim((string) preg_replace('/^\S*\s/u', '', $current)); // não começar no meio de uma palavra
        };

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            if (preg_match('/^#{1,6}\s+(.+)$/u', $paragraph, $m) === 1 && ! str_contains($paragraph, "\n")) {
                $flush($currentHeading);
                $current = '';
                $heading = trim($m[1]);
                $currentHeading = $heading;

                continue;
            }

            // parágrafo maior que o limite: quebra por frases
            $pieces = mb_strlen($paragraph) > $max ? (preg_split('/(?<=[.!?])\s+/u', $paragraph) ?: [$paragraph]) : [$paragraph];
            foreach ($pieces as $piece) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($piece) + 2 > $max) {
                    $flush($currentHeading);
                }
                $current .= ($current === '' ? '' : "\n\n").$piece;
                $currentHeading = $heading;
            }
        }
        $flush($currentHeading);

        return $chunks;
    }
}
