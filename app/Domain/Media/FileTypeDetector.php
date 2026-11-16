<?php

namespace App\Domain\Media;

/** Tipo REAL do arquivo pelos magic bytes (nunca pela extensão ou pelo mime declarado). */
final class FileTypeDetector
{
    public const JPEG = 'image/jpeg';

    public const PNG = 'image/png';

    public const WEBP = 'image/webp';

    public const HEIC = 'image/heic';

    public const PDF = 'application/pdf';

    public function detect(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::JPEG,
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::PNG,
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::WEBP,
            substr($bytes, 4, 4) === 'ftyp' && in_array(substr($bytes, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true) => self::HEIC,
            str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-') => self::PDF,
            default => null,
        };
    }
}
