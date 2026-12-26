<?php

namespace App\Jobs;

use App\Domain\Ai\Assistant\Models\AssistantThread;
use App\Domain\Ai\Assistant\PanelAssistant;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Uma vez do assistente do painel, em segundo plano (com o Claude Code, cada chamada leva segundos). */
final class AssistantRunJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1500;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $threadId, public readonly int $userId, public readonly ?string $messageId = null)
    {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants, PanelAssistant $assistant): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $user = User::query()->find($this->userId);
        if ($tenant === null || $user === null) {
            return;
        }
        $tenants->runAs($tenant, function () use ($assistant, $user): void {
            $thread = AssistantThread::query()->find($this->threadId);
            if ($thread !== null) {
                $assistant->run($thread, $user, $this->messageId);
            }
        });
    }

    public function failed(?Throwable $e): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant !== null) {
            app(TenantContext::class)->runAs($tenant, fn () => PanelAssistant::isCurrent($this->threadId, $this->messageId) && AssistantThread::query()->whereKey($this->threadId)
                ->update(['status' => AssistantThread::FAILED, 'error' => 'O assistente parou com um erro interno: '.mb_substr((string) $e?->getMessage(), 0, 500)]));
        }
    }
}
