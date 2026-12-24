<?php

namespace App\Domain\Bitrix;

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Media\Models\MediaAnalysis;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/** Arquivos da conversa que vão para o deal: a última fatura aceita e o documento (frente e verso). */
final class DealFiles
{
    /** O job monta o corpo em memória (base64 + JSON): soma dos originais. */
    private const MAX_BYTES = 25 * 1024 * 1024;

    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic'];

    /** @return array{fields: array<string, list<array{0: string, 1: string}>>, pending: list<string>} */
    public function build(string $conversationId, string $name): array
    {
        $analyses = MediaAnalysis::query()->where('conversation_id', $conversationId)->where('status', MediaAnalysis::ANALYZED)
            ->whereIn('classification', ['fatura_energia', 'documento_identidade'])->orderByDesc('created_at')->orderByDesc('id')->get();

        $invoice = $analyses->first(fn (MediaAnalysis $a) => $a->classification === 'fatura_energia' && ($a->validations['fatura']['valida'] ?? false) === true);
        [$front, $back] = $this->sides($analyses->where('classification', 'documento_identidade'));

        $pending = [];
        $fields = [];
        $bytes = 0;
        $add = function (string $field, ?string $attachmentId, string $prefix, string $label) use (&$fields, &$pending, &$bytes, $name): void {
            $file = $attachmentId !== null ? MessageAttachment::query()->find($attachmentId) : null;
            $disk = Storage::disk((string) ($file->storage_disk ?? config('ane.media.disk')));
            $path = $file?->storage_path;
            if ($path === null || ! $disk->exists($path)) {
                $pending[] = $label;

                return;
            }
            if (($bytes += $disk->size($path)) > self::MAX_BYTES) {
                $pending[] = "$label (arquivo grande demais)";

                return;
            }
            $mime = (string) ($file->detected_mime ?? $file->declared_mime);
            $extension = self::EXTENSIONS[$mime] ?? (pathinfo((string) $file->filename, PATHINFO_EXTENSION) ?: 'bin');
            $fields[$field][] = ["$prefix($name).$extension", base64_encode((string) $disk->get($path))];
        };

        $add(DealMapper::FILE_INVOICE, $invoice?->attachment_id, 'fatura', 'Arquivo da fatura');
        $add(DealMapper::FILE_DOCUMENT, $front, 'documento', 'Arquivo do documento');
        if ($back !== null && $back !== $front) {
            $add(DealMapper::FILE_DOCUMENT, $back, 'documento_verso', 'Verso do documento');
        }

        return ['fields' => $fields, 'pending' => $pending];
    }

    /**
     * Anexos com a frente e o verso, do mais novo para o mais antigo. Um arquivo só com os dois lados basta.
     *
     * @param  Collection<int, MediaAnalysis>  $documents
     * @return array{0: string|null, 1: string|null}
     */
    private function sides(Collection $documents): array
    {
        $front = $back = null;
        foreach ($documents as $document) {
            if ($document->side === 'ambos' && $front === null && $back === null) {
                return [$document->attachment_id, null];
            }
            if ($document->side === 'verso') {
                $back ??= $document->attachment_id;
            } elseif ($document->side === 'frente' || $document->side === 'ambos') {
                $front ??= $document->attachment_id;
            }
        }

        return [$front ?? $documents->first(fn (MediaAnalysis $d) => $d->attachment_id !== $back)?->attachment_id, $back];
    }
}
