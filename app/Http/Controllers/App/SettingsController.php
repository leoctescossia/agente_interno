<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Supervision\TestSupervision;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Configurações do tenant no painel (só admin). Por ora, as opções do modo local (D-127). */
final class SettingsController
{
    use PanelContext;

    public function index(Request $request): Response
    {
        $this->ensureAdmin($request);

        return Inertia::render('Settings/Index', [
            'localMode' => TestSupervision::available(),
            'testSupervision' => data_get($this->tenant()->settings, TestSupervision::SETTING) === true,
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->ensureAdmin($request);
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
}
