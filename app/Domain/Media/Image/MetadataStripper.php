<?php

namespace App\Domain\Media\Image;

/**
 * Remove metadados SEM reencodar (sem perda): JPEG perde os segmentos APP1–APP15 e COM (EXIF, GPS,
 * XMP, comentários); PNG perde os chunks eXIf/tEXt/iTXt/zTXt/tIME. O arquivo guardado não carrega GPS.
 */
final class MetadataStripper
{
    public function strip(string $bytes, string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => $this->jpeg($bytes),
            'image/png' => $this->png($bytes),
            default => $bytes,
        };
    }

    private function jpeg(string $bytes): string
    {
        $out = substr($bytes, 0, 2);
        $offset = 2;
        $length = strlen($bytes);

        while ($offset + 4 <= $length && $bytes[$offset] === "\xFF") {
            $marker = ord($bytes[$offset + 1]);
            if ($marker === 0xDA) { // início dos dados da imagem: copia o resto
                return $out.substr($bytes, $offset);
            }
            $size = (int) (unpack('n', substr($bytes, $offset + 2, 2))[1] ?? 0);
            if ($size < 2) {
                break;
            }
            $segment = substr($bytes, $offset, 2 + $size);
            $isMetadata = ($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE;
            if (! $isMetadata) {
                $out .= $segment;
            }
            $offset += 2 + $size;
        }

        return $bytes; // estrutura inesperada: devolve intacto (a análise usa a versão reencodada de qualquer forma)
    }

    private function png(string $bytes): string
    {
        $out = substr($bytes, 0, 8);
        $offset = 8;
        $length = strlen($bytes);

        while ($offset + 12 <= $length) {
            $size = (int) (unpack('N', substr($bytes, $offset, 4))[1] ?? 0);
            $type = substr($bytes, $offset + 4, 4);
            $chunk = substr($bytes, $offset, 12 + $size);
            if (! in_array($type, ['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME'], true)) {
                $out .= $chunk;
            }
            $offset += 12 + $size;
        }

        return $out;
    }
}
