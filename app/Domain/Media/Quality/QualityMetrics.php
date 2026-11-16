<?php

namespace App\Domain\Media\Quality;

use GdImage;

/**
 * Métricas determinísticas (sem custo de modelo), medidas numa cópia de até 600 px:
 * foco = variância do Laplaciano; brilho = média de luminância (0–255);
 * reflexo = fração da imagem coberta por blocos 16×16 SATURADOS e uniformes (média ≥ 250, desvio < 4),
 * medida só quando a imagem não é majoritariamente branca (num scan, branco é o papel, não reflexo).
 */
final class QualityMetrics
{
    /** @return array{foco: float, brilho: float, reflexo: float, largura: int, altura: int} */
    public function measure(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, 600 / max($width, $height));
        $small = $scale < 1.0 ? imagescale($image, max(1, (int) ($width * $scale)), max(1, (int) ($height * $scale))) : $image;
        $small = $small instanceof GdImage ? $small : $image;

        $w = imagesx($small);
        $h = imagesy($small);
        $lum = [];
        $sum = 0.0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $l = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
                $lum[$y * $w + $x] = $l;
                $sum += $l;
            }
        }

        $n = max(1, $w * $h);
        $sorted = $lum;
        sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)] ?? 0;

        $glareBlocks = 0;
        $blocks = 0;
        if ($median < 235) {
            for ($by = 0; $by + 16 <= $h; $by += 16) {
                for ($bx = 0; $bx + 16 <= $w; $bx += 16) {
                    $blocks++;
                    $values = [];
                    for ($y = $by; $y < $by + 16; $y++) {
                        for ($x = $bx; $x < $bx + 16; $x++) {
                            $values[] = $lum[$y * $w + $x];
                        }
                    }
                    $avg = array_sum($values) / 256;
                    $dev = sqrt(array_sum(array_map(fn ($v) => ($v - $avg) ** 2, $values)) / 256);
                    if ($avg >= 250 && $dev < 4) {
                        $glareBlocks++;
                    }
                }
            }
        }
        $laplacian = [];
        for ($y = 1; $y < $h - 1; $y++) {
            for ($x = 1; $x < $w - 1; $x++) {
                $i = $y * $w + $x;
                $laplacian[] = 4 * $lum[$i] - $lum[$i - 1] - $lum[$i + 1] - $lum[$i - $w] - $lum[$i + $w];
            }
        }
        $count = max(1, count($laplacian));
        $mean = array_sum($laplacian) / $count;
        $variance = 0.0;
        foreach ($laplacian as $value) {
            $variance += ($value - $mean) ** 2;
        }

        return [
            'foco' => round($variance / $count, 2),
            'brilho' => round($sum / $n, 2),
            'reflexo' => $blocks > 0 ? round($glareBlocks / $blocks, 4) : 0.0,
            'largura' => $width,
            'altura' => $height,
        ];
    }
}
