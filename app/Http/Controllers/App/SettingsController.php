<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Supervision\TestSupervision;
use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Ai\Team\TeamSettings;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Media\ReaderModels;
use App\Domain\Memory\MemoryWindow;
use App\Domain\Panel\AuditLogger;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\TeamWebhooks;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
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
            'readers' => $this->readers(),
            'memoryDays' => MemoryWindow::days($this->tenant()),
        ]);
    }

    /** @return array<string, mixed> opções de leitura de imagens, PDFs e áudios (D-165) */
    private function readers(): array
    {
        $audio = $this->tenant()->setting(ReaderModels::AUDIO);

        return [
            'imageModelId' => $this->tenant()->setting(ReaderModels::IMAGE),
            'imageDefault' => (string) config('ane.llm.slots.media.model'),
            'imageModels' => ProviderModel::query()->with('connection')->where('enabled', true)->where('available', true)->orderBy('label')->get()
                ->filter(fn (ProviderModel $m) => $m->caps()->vision)
                ->map(fn (ProviderModel $m) => ['id' => $m->id, 'label' => $m->label.' · '.$m->connection->name])->values(),
            'audioConnectionId' => is_array($audio) ? ($audio['conexao'] ?? null) : null,
            'audioModel' => is_array($audio) ? ($audio['modelo'] ?? null) : null,
            'audioDefault' => (string) config('ane.media.audio.model'),
            'audioConnections' => ProviderConnection::query()->whereIn('type', ReaderModels::AUDIO_TYPES)->orderBy('name')->get()
                ->map(fn (ProviderConnection $c) => ['id' => $c->id, 'label' => $c->name.' · '.$c->type->label()])->values(),
        ];
    }

    private function updateReaders(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'readers' => ['required', 'array:image_model_id,audio_connection_id,audio_model', 'min:1'],
            'readers.image_model_id' => ['nullable', 'uuid'],
            'readers.audio_connection_id' => ['nullable', 'uuid'],
            'readers.audio_model' => ['nullable', 'required_with:readers.audio_connection_id', 'string', 'max:120'],
        ], ['readers.audio_model.required_with' => 'Informe o modelo de transcrição.'])['readers'];
        $tenant = $this->tenant();
        $settings = $tenant->settings;
        $before = $after = [];

        if (array_key_exists('image_model_id', $data)) {
            $id = $data['image_model_id'];
            if ($id !== null && ProviderModel::query()->where('enabled', true)->find($id)?->caps()->vision !== true) {
                throw ValidationException::withMessages(['readers.image_model_id' => 'Escolha um modelo habilitado que leia imagens.']);
            }
            $before[ReaderModels::IMAGE] = data_get($settings, ReaderModels::IMAGE);
            data_set($settings, ReaderModels::IMAGE, $after[ReaderModels::IMAGE] = $id);
        }
        if (array_key_exists('audio_connection_id', $data)) {
            $id = $data['audio_connection_id'];
            if ($id !== null && ! ProviderConnection::query()->whereIn('type', ReaderModels::AUDIO_TYPES)->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['readers.audio_connection_id' => 'Escolha uma conexão OpenAI ou compatível.']);
            }
            $before[ReaderModels::AUDIO] = data_get($settings, ReaderModels::AUDIO);
            $after[ReaderModels::AUDIO] = $id !== null ? ['conexao' => $id, 'modelo' => trim((string) $data['audio_model'])] : null;
            data_set($settings, ReaderModels::AUDIO, $after[ReaderModels::AUDIO]);
        }

        $tenant->forceFill(['settings' => $settings])->save();
        $audit->log(AuditLogger::SETTINGS, $tenant, $before, $after, user: $this->user($request));

        return back()->with('status', 'Configuração salva.');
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
        if ($request->has('memory_days')) {
            return $this->updateMemory($request, $audit);
        }
        if ($request->has('readers')) {
            return $this->updateReaders($request, $audit);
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

    /** Por quantos dias os agentes lembram das conversas (D-171). Vazio = sem limite. */
    private function updateMemory(Request $request, AuditLogger $audit): RedirectResponse
    {
        $days = $request->validate(['memory_days' => ['present', 'nullable', 'integer', 'between:1,'.MemoryWindow::MAX_DAYS]])['memory_days'];
        $days = $days !== null ? (int) $days : null;
        $tenant = $this->tenant();
        $settings = $tenant->settings;
        $before = MemoryWindow::days($tenant);
        data_set($settings, MemoryWindow::SETTING, $days);
        $tenant->forceFill(['settings' => $settings])->save();
        $audit->log(AuditLogger::SETTINGS, $tenant, [MemoryWindow::SETTING => $before], [MemoryWindow::SETTING => $days], user: $this->user($request));

        return back()->with('status', $days === null ? 'Memória dos agentes sem limite de tempo.' : "Os agentes lembram das conversas dos últimos $days dia(s).");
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
