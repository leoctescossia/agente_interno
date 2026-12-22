<?php

namespace App\Jobs;

use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Llm\LlmException;
use App\Domain\Media\Fetch\FetchFailed;
use App\Domain\Media\MediaPipeline;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Analisa um anexo na fila `media` (concorrência limitada no Horizon). Falha transitória
 * (modelo, download) → nova tentativa com backoff; esgotadas → falha registrada para o fluxo decidir.
 * Erro inesperado conta como transitório. A fila nunca repete sozinha: quem limita é `attempts`.
 */
final class AnalyzeAttachmentJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 180;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $attachmentId)
    {
        $this->onQueue((string) config('ane.media.queue'));
    }

    public static function dispatchSafely(MessageAttachment $attachment, ?int $delay = null): void
    {
        try {
            self::dispatch($attachment->tenant_id, $attachment->id)->delay($delay);
        } catch (Throwable $e) {
            Log::warning('midia.falha_ao_enfileirar', ['attachment_id' => $attachment->id, 'erro' => $e->getMessage()]);
        }
    }

    public function handle(TenantContext $tenants, MediaPipeline $pipeline): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'attachment_id' => $this->attachmentId]);

        $tenants->runAs($tenant, function () use ($pipeline): void {
            $attachment = MessageAttachment::query()->find($this->attachmentId);
            if ($attachment === null || ! in_array($attachment->status, MessageAttachment::IN_PROGRESS, true)) {
                return;
            }
            $max = (int) config('ane.media.max_attempts');
            // Worker morto no meio (ou erro ao registrar a falha): o sweep redespacha, mas sem passar do limite.
            if ($attachment->attempts >= $max) {
                $pipeline->fail($attachment, new RuntimeException('Tentativas de análise esgotadas. '.$attachment->error));

                return;
            }
            $attachment->increment('attempts');
            $attachment->update(['status' => 'processing']);

            try {
                $pipeline->process($attachment);
            } catch (Throwable $e) {
                $expected = $e instanceof LlmException || $e instanceof FetchFailed;
                if (! $expected) {
                    report($e);
                }
                if ((! $expected || $e->retryable) && $attachment->attempts < $max) {
                    $attachment->update(['status' => 'stored', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
                    self::dispatchSafely($attachment, [10, 30, 90][$attachment->attempts - 1] ?? 90);

                    return;
                }
                Log::warning('midia.analise_falhou', ['attachment_id' => $attachment->id, 'erro' => $e->getMessage()]);
                $pipeline->fail($attachment, $e);
            }
        });
    }
}
