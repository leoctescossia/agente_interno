<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Panel\AuditLogger;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\TeamWebhooks;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Webhooks das equipes em Configurações (D-157; só admin). */
final class TeamWebhookController
{
    use PanelContext;

    public function __construct(private readonly TeamWebhooks $webhooks, private readonly TeamRoster $roster, private readonly AuditLogger $audit) {}

    public function update(Request $request, string $supervisor): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'workflow_id' => ['sometimes', 'uuid'],
            'meta_token' => ['sometimes', 'nullable', 'string', 'max:2000', 'regex:/^[\x21-\x7E]+$/'],
            'send_images' => ['sometimes', 'boolean'],
            'outbound_log_url' => ['sometimes', 'nullable', 'url:https', 'max:500'],
            'outbound_sent_by' => ['sometimes', 'string', 'min:1', 'max:60'],
            'wait_s' => ['sometimes', 'integer', 'between:10,'.config('ane.webhook.max_wait_s')],
        ]);
        $team = $this->team($supervisor);
        $before = TeamWebhook::query()->where('supervisor_id', $team->id())->first()?->only(['enabled', 'workflow_id', 'wait_s', 'send_images', 'outbound_log_url', 'outbound_sent_by']);

        try {
            $webhook = $this->webhooks->save($team, $data);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->audit->log(AuditLogger::SETTINGS, $webhook, $before, [...$webhook->only(['enabled', 'workflow_id', 'wait_s', 'send_images', 'outbound_log_url', 'outbound_sent_by']), ...(array_key_exists('meta_token', $data) ? ['token_meta' => $data['meta_token'] === null ? 'removido' : 'trocado'] : [])], user: $this->user($request));

        return back()->with('status', 'Webhook da '.$team->name().' salvo.');
    }

    public function rotate(Request $request, string $supervisor): RedirectResponse
    {
        $this->ensureAdmin($request);
        $webhook = TeamWebhook::query()->where('supervisor_id', $this->team($supervisor)->id())->firstOrFail();
        $this->webhooks->rotate($webhook);
        $this->audit->log(AuditLogger::SETTINGS, $webhook, null, ['webhook' => 'endereço trocado'], user: $this->user($request));

        return back()->with('status', 'Endereço trocado. Atualize-o no sistema de chats.');
    }

    private function team(string $supervisor): Team
    {
        return $this->roster->find($supervisor) ?? abort(404);
    }
}
