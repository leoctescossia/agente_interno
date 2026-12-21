<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Panel\AuditLogger;
use App\Domain\Webhooks\ConversationDistributor;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\TeamWebhooks;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Distribuição dos clientes entre os atendentes de cada equipe, em Configurações (só admin). */
final class DistributionController
{
    use PanelContext;

    public function index(Request $request, TeamRoster $roster, ConversationDistributor $distributor): Response
    {
        $this->ensureAdmin($request);
        $saved = TeamWebhook::query()->get()->keyBy('supervisor_id');

        return Inertia::render('Settings/Distribution', [
            'teams' => array_map(function (Team $team) use ($saved, $distributor): array {
                $webhook = $saved->get($team->id());
                $ids = array_values(array_map(strval(...), $team->agents->keys()->all()));
                $loads = $webhook !== null ? $distributor->loads($webhook, $ids) : [];
                $totals = $webhook !== null ? $distributor->totals($webhook, $ids) : [];

                return [
                    'id' => $team->id(),
                    'name' => $team->name(),
                    'hasWebhook' => $webhook !== null,
                    'webhookOn' => $webhook !== null && $webhook->enabled,
                    'enabled' => $webhook !== null && $webhook->distribution_enabled,
                    'windowH' => $webhook !== null ? $webhook->distribution_window_h : 24,
                    'agents' => $team->agents->sortBy('name')->map(fn ($agent) => [
                        'id' => $agent->id,
                        'name' => $agent->name,
                        'shape' => $agent->avatar_shape,
                        'color' => $agent->avatar_color,
                        'paused' => $webhook !== null && in_array($agent->id, $webhook->distribution_paused, true),
                        'busy' => $loads[$agent->id] ?? 0,
                        'received' => $totals[$agent->id] ?? 0,
                    ])->values()->all(),
                ];
            }, $roster->teams()),
        ]);
    }

    public function update(Request $request, string $supervisor, TeamRoster $roster, TeamWebhooks $webhooks, AuditLogger $audit): RedirectResponse
    {
        $this->ensureAdmin($request);
        $team = $roster->find($supervisor) ?? abort(404);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'window_h' => ['sometimes', 'integer', 'between:1,168'],
            'paused' => ['sometimes', 'array'],
            'paused.*' => ['uuid'],
        ]);
        if (isset($data['paused'])) {
            // Só pausa quem é da equipe.
            $data['paused'] = array_values(array_intersect($data['paused'], array_map(strval(...), $team->agents->keys()->all())));
        }

        $before = TeamWebhook::query()->where('supervisor_id', $team->id())->first()?->only(['distribution_enabled', 'distribution_paused', 'distribution_window_h']);
        $webhook = $webhooks->save($team, array_filter([
            'distribution_enabled' => $data['enabled'] ?? null,
            'distribution_window_h' => $data['window_h'] ?? null,
            'distribution_paused' => $data['paused'] ?? null,
        ], fn ($v) => $v !== null));
        $audit->log(AuditLogger::SETTINGS, $webhook, $before, $webhook->only(['distribution_enabled', 'distribution_paused', 'distribution_window_h']), user: $this->user($request));

        return back()->with('status', 'Distribuição da '.$team->name().' salva.');
    }
}
