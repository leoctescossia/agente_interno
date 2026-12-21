<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Supervision\TestSupervision;
use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Ai\Team\TeamSettings;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Panel\AuditLogger;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\TeamWebhooks;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Configurações do tenant no painel (só admin). Por ora, as opções do modo local (D-127). */
final class SettingsController
{
    use PanelContext;

    public function index(Request $request, TeamRoster $roster, TeamWebhooks $webhooks): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Settings/Index', [
            'localMode' => TestSupervision::available(),
            'testSupervision' => data_get($this->tenant()->settings, TestSupervision::SETTING) === true,
            'team' => ['meetings' => TeamSettings::meetings($this->tenant()), 'csat' => TeamSettings::csat($this->tenant()), 'simulator' => TeamSettings::simulator($this->tenant())],
            'webhooks' => $this->webhooks($roster, $webhooks),
            'webhookMaxWait' => (int) config('ane.webhook.max_wait_s'),
        ]);
    }

    /** @return list<array<string, mixed>> uma linha por equipe, com ou sem webhook criado (D-157) */
    private function webhooks(TeamRoster $roster, TeamWebhooks $webhooks): array
    {
        $saved = TeamWebhook::query()->get()->keyBy('supervisor_id');

        return array_map(function (Team $team) use ($saved, $webhooks): array {
            $webhook = $saved->get($team->id());

            return [
                'id' => $team->id(),
                'name' => $team->name(),
                'enabled' => $webhook !== null && $webhook->enabled,
                'url' => $webhook !== null ? route('webhook.receive', ['token' => $webhook->token]) : null,
                'workflowId' => $webhook?->workflow_id,
                'waitS' => $webhook !== null ? $webhook->wait_s : (int) config('ane.webhook.wait_s'),
                'hasMetaToken' => $webhook?->meta_token !== null,
                'sendImages' => $webhook !== null && $webhook->send_images,
                'outboundLogUrl' => $webhook?->outbound_log_url,
                'outboundSentBy' => $webhook !== null ? $webhook->outbound_sent_by : 'ane',
                'lastReceivedAt' => $webhook?->last_received_at?->toIso8601String(),
                'workflows' => $webhooks->workflowsFor($team)->map(fn (Workflow $w) => ['id' => $w->id, 'name' => $w->name])->all(),
            ];
        }, $roster->teams());
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->ensureAdmin($request);
        if ($request->has('team')) {
            return $this->updateTeam($request, $audit);
        }
        $data = $request->validate(['test_supervision' => ['required', 'boolean']]);
        abort_unless(TestSupervision::available(), 403, 'Esta opção só existe no modo local.');

        $tenant = $this->tenant();
        $settings = $tenant->settings;
        $before = data_get($settings, TestSupervision::SETTING) === true;
        data_set($settings, TestSupervision::SETTING, (bool) $data['test_supervision']);
        $tenant->forceFill(['settings' => $settings])->save();
        $audit->log(AuditLogger::SETTINGS, $tenant, [TestSupervision::SETTING => $before], [TestSupervision::SETTING => (bool) $data['test_supervision']], user: $this->user($request));

        return back()->with('status', 'Configuração salva.');
    }

    /** Opções das equipes (D-146 a D-148): reuniões, pesquisa de satisfação e simulador nos índices. */
    private function updateTeam(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'team' => ['required', 'array:meetings,csat,simulator', 'min:1'],
            'team.*' => ['boolean'],
        ])['team'];
        $tenant = $this->tenant();
        $names = ['meetings' => TeamSettings::MEETINGS, 'csat' => TeamSettings::CSAT, 'simulator' => TeamSettings::SIMULATOR];
        $before = $after = [];
        foreach ($data as $key => $value) {
            $before[$names[$key]] = data_get($tenant->settings, $names[$key]);
            $after[$names[$key]] = (bool) $value;
        }
        // Religar as reuniões recomeça a contagem: o tempo desligado não vira reunião perdida.
        TeamSettings::save($tenant, $after + (($data['meetings'] ?? false) ? [TeamSettings::SINCE => now()->toIso8601String()] : []));
        $audit->log(AuditLogger::SETTINGS, $tenant, $before, $after, user: $this->user($request));

        return back()->with('status', 'Configuração salva.');
    }
}
