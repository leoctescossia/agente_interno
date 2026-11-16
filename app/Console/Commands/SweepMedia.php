<?php

namespace App\Console\Commands;

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\AnalyzeAttachmentJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:sweep-media {--grace=180 : segundos sem andamento}')]
#[Description('Redespacha análises de anexos paradas (job perdido, Redis fora, worker morto)')]
final class SweepMedia extends Command
{
    public function handle(TenantContext $tenants): int
    {
        $count = $tenants->runAsSystem(function (): int {
            $stuck = MessageAttachment::query()
                ->whereIn('status', MessageAttachment::IN_PROGRESS)
                ->where('updated_at', '<', now()->subSeconds((int) $this->option('grace')))
                ->limit(500)->get();
            foreach ($stuck as $attachment) {
                if ($attachment->status === 'processing') {
                    $attachment->update(['status' => 'stored']);
                }
                AnalyzeAttachmentJob::dispatchSafely($attachment);
            }

            return $stuck->count();
        });

        if ($count > 0) {
            $this->info("Anexos redespachados: $count");
        }

        return self::SUCCESS;
    }
}
