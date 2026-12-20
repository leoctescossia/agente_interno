<?php

namespace App\Domain\Media\Image;

use App\Domain\Media\MediaProblem;
use GdImage;

/**
 * Operações de imagem com GD: decodificar com limite de dimensão (contra "bombas"), corrigir a
 * orientação pelo EXIF e gerar variantes JPEG. Reencodar descarta TODOS os metadados (EXIF/GPS).
 */
final class ImageToolkit
{
    public function load(string $bytes): GdImage
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'imagem_ilegivel');
        }
        $max = (int) config('ane.media.max_dimension_px');
        if ($info[0] > $max || $info[1] > $max || (int) config('ane.media.max_pixels') < $info[0] * $info[1]) {
            throw new MediaProblem(MediaProblem::GRANDE, "dimensao {$info[0]}x{$info[1]}");
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'decodificacao');
        }

        return $info[2] === IMAGETYPE_JPEG ? $this->orient($image, self::orientation($bytes)) : $image;
    }

    /** JPEG redimensionado (lado maior ≤ $maxSide), sem metadados. */
    public function jpeg(GdImage $image, int $maxSide, int $quality = 85): string
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1.0, $maxSide / max($w, $h));
        $target = $scale < 1.0 ? imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)), IMG_BICUBIC) : $image;

        ob_start();
        imagejpeg($target instanceof GdImage ? $target : $image, null, $quality);

        return (string) ob_get_clean();
    }

    /** Parte de cima da página ampliada (até 2×), para reler o cabeçalho com letra miúda. */
    public function top(GdImage $image, int $maxSide, int $quality = 92): string
    {
        $w = imagesx($image);
        $h = max(1, (int) round(imagesy($image) * 0.55));
        $crop = imagecrop($image, ['x' => 0, 'y' => 0, 'width' => $w, 'height' => $h]);
        if (! $crop instanceof GdImage) {
            return $this->jpeg($image, $maxSide, $quality);
        }
        $scale = min(2.0, $maxSide / max($w, $h));
        $scaled = $scale > 1.0 ? imagescale($crop, (int) round($w * $scale), (int) round($h * $scale), IMG_BICUBIC) : $crop;

        return $this->jpeg($scaled instanceof GdImage ? $scaled : $crop, $maxSide, $quality);
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    /** Tag Orientation (0x0112) do EXIF de um JPEG, lida direto dos bytes (1 = normal). */
    public static function orientation(string $jpeg): int
    {
        $offset = 2;
        $length = strlen($jpeg);
        while ($offset + 4 <= $length && $jpeg[$offset] === "\xFF") {
            $marker = ord($jpeg[$offset + 1]);
            $size = unpack('n', substr($jpeg, $offset + 2, 2))[1] ?? 0;
            if ($marker === 0xE1 && substr($jpeg, $offset + 4, 6) === "Exif\0\0") {
                return self::orientationFromTiff(substr($jpeg, $offset + 10, $size - 8));
            }
            if ($marker === 0xDA || $size < 2) {
                break;
            }
            $offset += 2 + $size;
        }

        return 1;
    }

    private static function orientationFromTiff(string $tiff): int
    {
        $little = substr($tiff, 0, 2) === 'II';
        $u16 = fn (int $at) => (int) (unpack($little ? 'v' : 'n', substr($tiff, $at, 2))[1] ?? 0);
        $u32 = fn (int $at) => (int) (unpack($little ? 'V' : 'N', substr($tiff, $at, 4))[1] ?? 0);

        $ifd = $u32(4);
        $entries = $u16($ifd);
        for ($i = 0; $i < $entries; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($u16($entry) === 0x0112) {
                $value = $u16($entry + 8);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }
}
