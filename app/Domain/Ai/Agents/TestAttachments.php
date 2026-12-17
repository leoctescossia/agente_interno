<?php

namespace App\Domain\Ai\Agents;

use App\Domain\Ai\Agents\Models\AgentTestChat;
use App\Domain\Media\FileTypeDetector;
use App\Domain\Media\Image\HeicConverter;
use App\Domain\Media\Image\ImageToolkit;
use App\Domain\Media\MediaProblem;
use App\Domain\Media\Pdf\PdfToolkit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Anexos da aba Conversa do agente (D-126): imagem ou PDF vira JPEG sem metadados (até
 * PDF_PAGES páginas) e, no PDF, a camada de texto também vai junto. Os arquivos ficam no disco
 * de mídia, numa pasta da conversa de teste, e somem quando ela é apagada.
 */
final class TestAttachments
{
    public const PDF_PAGES = 5;

    public const MAX_SIDE = 1600;

    public const PDF_DPI = 120;

    public const MAX_TEXT = 30000;

    /** Quantos anexos (os mais recentes) vão como imagem ao modelo; os anteriores ficam só como referência. */
    public const IMAGES_IN_HISTORY = 3;

    public function __construct(
        private readonly FileTypeDetector $detector,
        private readonly ImageToolkit $images,
        private readonly HeicConverter $heic,
        private readonly PdfToolkit $pdfs,
    ) {}

    /**
     * @return array{name: string, kind: 'imagem'|'pdf', pages: int, totalPages: int, files: list<string>, textPath: string|null}
     *
     * @throws ValidationException
     */
    public function store(UploadedFile $file, AgentTestChat $chat): array
    {
        $bytes = (string) file_get_contents((string) $file->getRealPath());
        $mime = $this->detector->detect($bytes);
        $name = mb_substr($file->getClientOriginalName(), 0, 120);
        $dir = self::dir($chat).'/'.Str::lower(Str::random(10));
        $disk = Storage::disk(self::disk());

        try {
            if ($mime === FileTypeDetector::PDF) {
                $tmp = tempnam(sys_get_temp_dir(), 'tpdf');
                file_put_contents($tmp, $bytes);
                try {
                    $total = $this->pdfs->info($tmp)['pages'];
                    $pages = min($total, self::PDF_PAGES);
                    $files = [];
                    $text = [];
                    for ($p = 1; $p <= $pages; $p++) {
                        $jpeg = $this->images->jpeg($this->images->load($this->pdfs->render($tmp, $p, self::PDF_DPI)), self::MAX_SIDE);
                        $disk->put($files[] = "$dir/p$p.jpg", $jpeg);
                        $pageText = $this->pdfs->text($tmp, $p);
                        if ($pageText !== '') {
                            $text[] = "--- página $p ---\n$pageText";
                        }
                    }
                } finally {
                    @unlink($tmp);
                }
                $textPath = null;
                if ($text !== []) {
                    $disk->put($textPath = "$dir/texto.txt", mb_substr(implode("\n\n", $text), 0, self::MAX_TEXT));
                }

                return ['name' => $name, 'kind' => 'pdf', 'pages' => $pages, 'totalPages' => $total, 'files' => $files, 'textPath' => $textPath];
            }

            if (in_array($mime, [FileTypeDetector::JPEG, FileTypeDetector::PNG, FileTypeDetector::WEBP, FileTypeDetector::HEIC], true)) {
                $source = $mime === FileTypeDetector::HEIC ? $this->heic->toJpeg($bytes) : $bytes;
                $disk->put($path = "$dir/imagem.jpg", $this->images->jpeg($this->images->load($source), self::MAX_SIDE));

                return ['name' => $name, 'kind' => 'imagem', 'pages' => 1, 'totalPages' => 1, 'files' => [$path], 'textPath' => null];
            }
        } catch (MediaProblem $e) {
            $disk->deleteDirectory($dir);
            throw ValidationException::withMessages(['file' => 'Não consegui ler o arquivo ('.$e->getMessage().').']);
        }

        throw ValidationException::withMessages(['file' => 'Envie uma imagem (JPG, PNG, WEBP, HEIC) ou um PDF.']);
    }

    /**
     * @param  array<string, mixed>  $attachment
     * @return list<array{data_uri: string, detail: 'high'}>
     */
    public function images(array $attachment): array
    {
        $disk = Storage::disk(self::disk());
        $out = [];
        foreach ((array) ($attachment['files'] ?? []) as $path) {
            if (is_string($path) && $disk->exists($path)) {
                $out[] = ['data_uri' => 'data:image/jpeg;base64,'.base64_encode((string) $disk->get($path)), 'detail' => 'high'];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $attachment */
    public function text(array $attachment): string
    {
        $path = $attachment['textPath'] ?? null;

        return is_string($path) && Storage::disk(self::disk())->exists($path) ? (string) Storage::disk(self::disk())->get($path) : '';
    }

    /**
     * Bytes de uma página do anexo (para a miniatura no painel), ou null.
     *
     * @param  array<string, mixed>  $attachment
     */
    public function page(array $attachment, int $index): ?string
    {
        $path = ((array) ($attachment['files'] ?? []))[$index] ?? null;

        return is_string($path) && Storage::disk(self::disk())->exists($path) ? (string) Storage::disk(self::disk())->get($path) : null;
    }

    public function purge(AgentTestChat $chat): void
    {
        Storage::disk(self::disk())->deleteDirectory(self::dir($chat));
    }

    private static function dir(AgentTestChat $chat): string
    {
        return $chat->tenant_id.'/testes-agente/'.$chat->id;
    }

    private static function disk(): string
    {
        return (string) config('ane.media.disk');
    }
}
