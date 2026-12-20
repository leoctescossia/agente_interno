<?php

namespace App\Domain\Media\Audio;

/** Formato de áudio pelos bytes do arquivo (D-158). Devolve o mime e a extensão que a transcrição espera. */
final class AudioTypeDetector
{
    /**
     * @param  bool  $declaredAudio  quem enviou disse que é áudio: mp4 e webm também guardam vídeo
     * @return array{mime: string, extension: string}|null
     */
    public function detect(string $bytes, bool $declaredAudio): ?array
    {
        $brand = substr($bytes, 4, 4) === 'ftyp' ? substr($bytes, 8, 4) : null;

        return match (true) {
            str_starts_with($bytes, 'OggS') => ['mime' => 'audio/ogg', 'extension' => 'ogg'],
            str_starts_with($bytes, 'ID3'), preg_match('/^\xFF[\xE2\xE3\xF2\xF3\xFA\xFB]/', $bytes) === 1 => ['mime' => 'audio/mpeg', 'extension' => 'mp3'],
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE' => ['mime' => 'audio/wav', 'extension' => 'wav'],
            str_starts_with($bytes, 'fLaC') => ['mime' => 'audio/flac', 'extension' => 'flac'],
            in_array($brand, ['M4A ', 'M4B '], true), $declaredAudio && in_array($brand, ['mp42', 'mp41', 'isom', 'iso2', 'dash'], true) => ['mime' => 'audio/mp4', 'extension' => 'm4a'],
            $declaredAudio && str_starts_with($bytes, "\x1A\x45\xDF\xA3") => ['mime' => 'audio/webm', 'extension' => 'webm'],
            default => null,
        };
    }
}
