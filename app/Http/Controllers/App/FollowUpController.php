<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\FollowUp\FollowUp;
use App\Domain\FollowUp\FollowUpSettings;
use App\Domain\FollowUp\FollowUpWriter;
use App\Domain\Panel\AuditLogger;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Follow-up de leads por equipe, em Configurações (só admin). */
final class FollowUpController
{
    use PanelContext;

    public function index(Request $request, TeamRoster $roster): Response
    {
        $this->ensureAdmin($request);
        $webhooks = TeamWebhook::query()->get()->keyBy('supervisor_id');

        return Inertia::render('Settings/FollowUp', [
            'agents' => Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->whereNotNull('published_version_id')->orderBy('name')
                ->get(['id', 'name'])->map(fn (Agent $a) => ['id' => $a->id, 'name' => $a->name])->values(),
            'teams' => array_map(function (Team $team) use ($webhooks): array {
                $webhook = $webhooks->get($team->id());
                $recent = $webhook === null ? collect() : FollowUp::query()->where('team_webhook_id', $webhook->id)->latest('updated_at')->limit(30)->get();
                $contacts = Conversation::query()->whereIn('id', $recent->pluck('conversation_id'))->pluck('wa_contact', 'id');

                return [
                    'id' => $team->id(),
                    'name' => $team->name(),
                    'hasWebhook' => $webhook !== null,
                    'hasToken' => $webhook?->meta_token !== null,
                    'settings' => FollowUpSettings::from($webhook?->follow_up)->toArray(),
                    'leads' => $recent->map(fn (FollowUp $f) => ['id' => $f->id, 'conversationId' => $f->conversation_id, 'contact' => $contacts[$f->conversation_id] ?? '',
                        'status' => $f->status, 'sent' => $f->sent, 'step' => $f->step, 'note' => $f->note, 'lastContactAt' => $f->last_contact_at?->toIso8601String()])->values()->all(),
                ];
            }, $roster->teams()),
        ]);
    }

    public function update(Request $request, string $supervisor, TeamRoster $roster, AuditLogger $audit): RedirectResponse
    {
        $this->ensureAdmin($request);
        $team = $roster->find($supervisor) ?? abort(404);
        $webhook = TeamWebhook::query()->where('supervisor_id', $team->id())->first()
            ?? throw ValidationException::withMessages(['enabled' => 'Ligue o webhook desta equipe em Configurações antes.']);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'agent_id' => ['nullable', 'required_if_accepted:enabled', 'uuid'],
            'days' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'days.*' => ['integer', 'between:1,60'],
            'start_hour' => ['required', 'integer', 'between:7,20'],
            'end_hour' => ['required', 'integer', 'gt:start_hour', 'max:21'],
            'skip_stages' => ['present', 'array'],
            'skip_stages.*' => ['string', 'max:60'],
            'offer' => ['nullable', 'string', 'max:1000'],
            'templates' => ['present', 'array', 'max:5'],
            'templates.*' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'template_language' => ['required', 'string', 'max:10'],
            'template_variable' => ['required', 'boolean'],
            'lookback_days' => ['required', 'integer', 'between:1,90'],
        ]);
        $data['days'] = array_values(array_map(intval(...), $data['days']));
        $sorted = array_values(array_unique($data['days']));
        sort($sorted);
        if ($sorted !== $data['days']) {
            throw ValidationException::withMessages(['days' => 'Os dias precisam ser crescentes, sem repetir.']);
        }
        if (($data['agent_id'] ?? null) !== null && ! Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->whereNotNull('published_version_id')->whereKey($data['agent_id'])->exists()) {
            throw ValidationException::withMessages(['agent_id' => 'Escolha um agente de atendimento publicado.']);
        }
        $data['templates'] = array_values(array_map(fn ($t) => (string) $t, $data['templates']));
        $data['offer'] = (string) ($data['offer'] ?? '');

        $before = $webhook->follow_up;
        $webhook->forceFill(['follow_up' => FollowUpSettings::from($data)->toArray()])->save();
        // Trocar o agente vale para as sequências em andamento.
        if (($data['agent_id'] ?? null) !== null) {
            FollowUp::query()->where('team_webhook_id', $webhook->id)->update(['agent_id' => $data['agent_id']]);
        }
        $audit->log(AuditLogger::SETTINGS, $webhook, ['follow_up' => $before], ['follow_up' => $webhook->follow_up], user: $this->user($request));

        return back()->with('status', 'Follow-up da '.$team->name().' salvo.');
    }

    /** Cria o rascunho do vendedor de follow-up, com o modelo de um atendente já publicado. */
    public function createAgent(Request $request, AgentService $agents): RedirectResponse
    {
        $this->ensureAdmin($request);
        $model = Agent::query()->active()->where('kind', Agent::KIND_SERVICE)->whereNotNull('provider_model_id')->orderBy('name')->value('provider_model_id');
        $agent = $agents->create([
            'name' => 'Vendedor de follow-up',
            'role' => 'Retoma os leads que não fecharam e conduz para a venda',
            'instructions' => FollowUpWriter::PLAYBOOK,
            'prompt' => 'Você é um vendedor experiente, direto e cordial. Retoma quem não fechou e conduz para o fechamento, sem pressionar nem inventar. Complete aqui o que a empresa vende e as principais objeções.',
            'prompt_mode' => Agent::MODE_MANUAL,
            'provider_model_id' => $model,
        ]);

        return back()->with('status', "Agente \"{$agent->name}\" criado como rascunho. Revise o prompt e publique em Agentes.");
    }
}
