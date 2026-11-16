<?php

namespace App\Console\Commands;

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Retenção (D-06): apaga o arquivo original vencido; ficam só os campos extraídos (media_analyses).
 * Um arquivo só é apagado quando nenhum outro anexo ainda dentro do prazo aponta para ele.
 */
#[Signature('ane:purge-media {--limit=1000}')]
#[Description('Apaga arquivos de mídia com retenção vencida')]
final class PurgeMedia extends Command
{
    public function handle(TenantContext $tenants): int
    {
        $count = $tenants->runAsSystem(function (): int {
            $count = 0;
            $expired = MessageAttachment::query()->whereNotNull('storage_path')->where('purge_after', '<', now())
                ->where('status', '!=', 'purged')->limit((int) $this->option('limit'))->get();

            foreach ($expired as $attachment) {
                $stillUsed = MessageAttachment::query()->where('storage_path', $attachment->storage_path)
                    ->whereKeyNot($attachment->id)->where(fn ($q) => $q->whereNull('purge_after')->orWhere('purge_after', '>=', now()))->exists();
                if (! $stillUsed) {
                    Storage::disk((string) ($attachment->storage_disk ?? config('ane.media.disk')))->delete((string) $attachment->storage_path);
                }
                $attachment->update(['status' => 'purged', 'storage_path' => null]);
                $count++;
            }

            return $count;
        });

        Log::info('midia.expurgo', ['anexos' => $count]);
        $this->info("Arquivos expurgados: $count");

        return self::SUCCESS;
    }
}
