<?php

namespace App\Domain\Media\Pdf;

use App\Domain\Media\MediaProblem;
use Illuminate\Support\Facades\Process;

/** PDF com poppler: páginas, senha, camada de texto por página e renderização em JPEG. */
final class PdfToolkit
{
    /** @return array{pages: int} */
    public function info(string $path): array
    {
        $result = Process::timeout((int) config('ane.media.process_timeout_s'))->run(['pdfinfo', $path]);
        $output = $result->output().$result->errorOutput();

        if (! $result->successful()) {
            if (preg_match('/incorrect password|encrypted/i', $output) === 1) {
                throw new MediaProblem(MediaProblem::SENHA);
            }
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'pdf');
        }

        if (preg_match('/^Pages:\s+(\d+)/m', $result->output(), $m) !== 1 || (int) $m[1] < 1) {
            throw new MediaProblem(MediaProblem::CORROMPIDO, 'pdf_sem_paginas');
        }

        return ['pages' => (int) $m[1]];
    }

    /**
     * Versão sem senha do PDF, com a primeira senha que servir; null se nenhuma abrir. A senha vai pela
     * entrada padrão, para não aparecer na lista de processos.
     *
     * @param  list<string>  $passwords
     */
    public function decrypt(string $bytes, array $passwords): ?string
    {
        $in = (string) tempnam(sys_get_temp_dir(), 'pdflock');
        $out = $in.'.aberto';
        file_put_contents($in, $bytes);
        try {
            foreach ($passwords as $password) {
                $result = Process::timeout((int) config('ane.media.process_timeout_s'))->input($password."\n")
                    ->run(['qpdf', '--password-file=-', '--decrypt', $in, $out]);
                // 3 = aberto com avisos (PDF com pequenos defeitos).
                if (in_array($result->exitCode(), [0, 3], true) && is_file($out) && filesize($out) > 0) {
                    return (string) file_get_contents($out);
                }
            }

            return null;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    public function text(string $path, int $page): string
    {
        $result = Process::timeout((int) config('ane.media.process_timeout_s'))
            ->run(['pdftotext', '-layout', '-f', (string) $page, '-l', (string) $page, '-enc', 'UTF-8', $path, '-']);

        return $result->successful() ? trim($result->output()) : '';
    }

    public function render(string $path, int $page, int $dpi): string
    {
        $prefix = tempnam(sys_get_temp_dir(), 'pdfpg');
        try {
            $result = Process::timeout((int) config('ane.media.process_timeout_s'))
                ->run(['pdftoppm', '-r', (string) $dpi, '-f', (string) $page, '-l', (string) $page, '-jpeg', '-singlefile', $path, $prefix]);
            if (! $result->successful() || ! is_file($prefix.'.jpg')) {
                throw new MediaProblem(MediaProblem::CORROMPIDO, "pdf_pagina_$page");
            }

            return (string) file_get_contents($prefix.'.jpg');
        } finally {
            @unlink($prefix);
            @unlink($prefix.'.jpg');
        }
    }
}
