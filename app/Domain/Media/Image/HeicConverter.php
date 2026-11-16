<?php

namespace App\Domain\Media\Image;

use App\Domain\Media\MediaProblem;
use Illuminate\Support\Facades\Process;

/** HEIC/HEIF → JPEG com libheif (heif-convert ou heif-dec), instalados na imagem do container. */
final class HeicConverter
{
    public static function available(): bool
    {
        return self::binary() !== null;
    }

    public function toJpeg(string $bytes): string
    {
        $binary = self::binary() ?? throw new MediaProblem(MediaProblem::FORMATO, 'heic_sem_conversor');

        $in = tempnam(sys_get_temp_dir(), 'heic');
        $out = $in.'.jpg';
        file_put_contents($in, $bytes);

        try {
            $command = $binary === 'heif-dec' ? [$binary, $in, '-o', $out] : [$binary, $in, $out];
            $result = Process::timeout((int) config('ane.media.process_timeout_s'))->run($command);
            if (! $result->successful() || ! is_file($out)) {
                throw new MediaProblem(MediaProblem::CORROMPIDO, 'heic_invalido');
            }

            return (string) file_get_contents($out);
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    private static function binary(): ?string
    {
        foreach (['heif-convert', 'heif-dec'] as $binary) {
            if (Process::run(['sh', '-c', 'command -v '.$binary])->successful()) {
                return $binary;
            }
        }

        return null;
    }
}
