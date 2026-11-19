<?php

namespace App\Console\Commands;

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copia os arquivos de mídia de um disco para outro (ex.: local → S3) e atualiza o disco de cada anexo.
 * Idempotente e retomável: copia, confere o conteúdo lido de volta e só então troca o storage_disk.
 * Com --delete-source apaga a origem depois (só quando nenhum outro anexo ainda a usa).
 */
#[Signature('ane:media:move-disk {--to=media_s3 : disco de destino} {--from= : só anexos deste disco (padrão: todos os outros)} {--limit=500} {--delete-source} {--dry-run}')]
#[Description('Move os arquivos de mídia para outro disco (ex.: local → S3)')]
final class MoveMediaDisk extends Command
{
    public function handle(TenantContext $tenants): int
    {
        $to = (string) $this->option('to');
        if (config("filesystems.disks.$to") === null) {
            $this->error("Disco `$to` não existe em config/filesystems.php.");

            return self::FAILURE;
        }

        [$moved, $failed] = $tenants->runAsSystem(function () use ($to): array {
            $query = MessageAttachment::query()->whereNotNull('storage_path')->where('status', '!=', 'purged')
                ->where(fn ($q) => $q->whereNull('storage_disk')->orWhere('storage_disk', '!=', $to))
                ->when($this->option('from'), fn ($q, $from) => $q->where('storage_disk', $from))
                ->orderBy('id')->limit((int) $this->option('limit'));

            $moved = 0;
            $failed = 0;
            foreach ($query->get() as $attachment) {
                $from = (string) ($attachment->storage_disk ?? 'media');
                $path = (string) $attachment->storage_path;
                if ($this->option('dry-run')) {
                    $this->line("$from:$path → $to");
                    $moved++;

                    continue;
                }

                try {
                    $this->copy($from, $to, $path);
                    $attachment->update(['storage_disk' => $to]);
                    $moved++;
                    if ($this->option('delete-source') && ! $this->stillUsed($from, $path)) {
                        Storage::disk($from)->delete($path);
                    }
                } catch (Throwable $e) {
                    $failed++;
                    Log::warning('midia.mover_disco.falhou', ['attachment_id' => $attachment->id, 'erro' => $e->getMessage()]);
                    $this->warn("{$attachment->id}: {$e->getMessage()}");
                }
            }

            return [$moved, $failed];
        });

        $this->info(($this->option('dry-run') ? 'A mover' : 'Movidos').": $moved · falhas: $failed");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function copy(string $from, string $to, string $path): void
    {
        $source = Storage::disk($from);
        $target = Storage::disk($to);
        $bytes = $source->get($path) ?? throw new \RuntimeException("arquivo ausente em $from");
        $hash = hash('sha256', $bytes);

        if (! $target->exists($path) || hash('sha256', (string) $target->get($path)) !== $hash) {
            $target->put($path, $bytes);
        }
        if (hash('sha256', (string) $target->get($path)) !== $hash) {
            throw new \RuntimeException('conteúdo divergente após a cópia');
        }
    }

    private function stillUsed(string $disk, string $path): bool
    {
        return MessageAttachment::query()->where('storage_path', $path)->where('storage_disk', $disk)->exists();
    }
}
