<?php

namespace App\Domain\Ai\Management;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Jobs\ManagerRunJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Quando acionar os gerentes (D-121): erro que se repete e relatório periódico. */
final class ManagementTriggers
{
    private const REPEAT_WINDOW_DAYS = 7;

    /** Não reanalisa o mesmo agente pelo mesmo gerente antes disso. */
    private const REPEAT_COOLDOWN_HOURS = 24;

    /**
     * Gerentes publicados do tenant atual, com a configuração publicada.
     *
     * @return Collection<int, Agent>
     */
    public static function managers(): Collection
    {
        return Agent::query()->active()->where('kind', Agent::KIND_SUPERVISION)->whereNotNull('published_version_id')->with('publishedVersion')->get()
            ->filter(fn (Agent $a) => Agent::supervisionSettings($a->publishedVersion->settings ?? [])['nivel'] === Agent::LEVEL_MANAGER)->values();
    }

    /** Depois de uma revisão com bronca: se o agente já acumulou broncas no período, aciona os gerentes dele. */
    public function afterReview(SupervisionReview $review): void
    {
        $scolded = $review->feedbacks()->where('kind', 'bronca')->pluck('agent_id')->unique()->all();
        if ($scolded === []) {
            return;
        }
        foreach (self::managers() as $manager) {
            $settings = Agent::supervisionSettings($manager->publishedVersion->settings ?? []);
            if ($settings['repeticao'] === 0 || ! in_array($review->supervisor_id, $settings['supervisiona'], true)) {
                continue;
            }
            foreach ($scolded as $agentId) {
                $count = AgentFeedback::query()->where('agent_id', $agentId)->where('kind', 'bronca')
                    ->whereNull('meeting_id') // a bronca na reunião comenta erros já contados nas revisões
                    ->where('created_at', '>=', now()->subDays(self::REPEAT_WINDOW_DAYS))->count();
                $recent = ManagementReport::query()->where('manager_id', $manager->id)->where('trigger', ManagementReport::REPEAT)
                    ->where('focus_agent_id', $agentId)->where('created_at', '>=', now()->subHours(self::REPEAT_COOLDOWN_HOURS))->exists();
                if ($count >= $settings['repeticao'] && ! $recent) {
                    ManagerRunJob::dispatch($manager->tenant_id, $manager->id, ManagementReport::REPEAT, $agentId);
                }
            }
        }
    }

    /** Relatórios periódicos devidos no tenant atual (chamado de hora em hora). */
    public function duePeriodic(?Carbon $now = null): int
    {
        $now ??= now();
        $count = 0;
        foreach (self::managers() as $manager) {
            $period = Agent::supervisionSettings($manager->publishedVersion->settings ?? [])['relatorio'];
            if ($period === 'desligado') {
                continue;
            }
            $since = $period === ManagementReport::DAILY ? $now->copy()->subDay() : $now->copy()->subDays(7);
            $done = ManagementReport::query()->where('manager_id', $manager->id)->where('trigger', $period)
                ->where('created_at', '>', $since->copy()->addMinutes(30))->exists();
            if (! $done) {
                ManagerRunJob::dispatch($manager->tenant_id, $manager->id, $period);
                $count++;
            }
        }

        return $count;
    }
}
