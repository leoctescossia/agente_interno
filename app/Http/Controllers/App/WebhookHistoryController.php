<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\Models\WebhookReceipt;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Histórico de tudo que os webhooks das equipes receberam (só admin: o conteúdo traz dados dos clientes). */
final class WebhookHistoryController
{
    use PanelContext;

    private const RESULTS = ['respondida', 'processando', 'sem_resposta', 'ia_desligada', 'rejeitada', 'erro'];

    public function index(Request $request, TeamRoster $roster): Response
    {
        $this->ensureAdmin($request);
        $filters = $request->validate([
            'equipe' => ['nullable', 'uuid'],
            'resultado' => ['nullable', 'in:'.implode(',', [...self::RESULTS, 'sem_fim'])],
            'contato' => ['nullable', 'string', 'max:80'],
        ]);

        $names = [];
        $webhooks = TeamWebhook::query()->get();
        foreach ($webhooks as $webhook) {
            $names[$webhook->id] = $roster->find($webhook->supervisor_id)?->name() ?? 'Equipe removida';
        }

        $query = WebhookReceipt::query()->orderByDesc('received_at');
        if (($filters['equipe'] ?? null) !== null) {
            $query->where('team_webhook_id', $filters['equipe']);
        }
        if (($filters['resultado'] ?? null) === 'sem_fim') {
            $query->whereNull('http_status');
        } elseif (($filters['resultado'] ?? null) !== null) {
            $query->where('result', $filters['resultado']);
        }
        if (($filters['contato'] ?? null) !== null) {
            $query->where('contact', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $filters['contato']).'%');
        }
        $page = $query->paginate(50)->withQueryString();
        $selected = is_string($request->query('ver')) && preg_match('/^[0-9a-f-]{36}$/i', $request->query('ver')) === 1
            ? WebhookReceipt::query()->find($request->query('ver')) : null;

        return Inertia::render('Webhooks/History', [
            'receipts' => [
                'data' => collect($page->items())->map(fn (WebhookReceipt $r) => self::row($r, $names))->values(),
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
                'total' => $page->total(),
            ],
            'selected' => $selected !== null ? [
                ...self::row($selected, $names),
                'headers' => $selected->headers ?? (object) [],
                'body' => $selected->body,
                'bodyBytes' => $selected->body_bytes,
                'bodyTruncated' => $selected->body_truncated,
                'errorDetail' => $selected->error_detail,
                'response' => $selected->response_body,
                'userAgent' => $selected->user_agent,
            ] : null,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'teams' => collect($names)->map(fn (string $name, string $id) => ['id' => $id, 'name' => $name])->values(),
            'results' => self::RESULTS,
            'retentionDays' => (int) config('ane.webhook.receipts_days'),
        ]);
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function row(WebhookReceipt $r, array $names): array
    {
        return [
            'id' => $r->id,
            'receivedAt' => $r->received_at->toIso8601String(),
            'team' => $names[$r->team_webhook_id] ?? 'Equipe removida',
            'method' => $r->method,
            'ip' => $r->ip,
            'contact' => $r->contact,
            'messages' => $r->messages_count,
            'httpStatus' => $r->http_status,
            'result' => $r->result,
            'errorCode' => $r->error_code,
            'durationMs' => $r->duration_ms,
        ];
    }
}
