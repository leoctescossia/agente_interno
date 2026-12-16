<?php

namespace App\Http\Controllers\App;

use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\Models\DeliveryAttempt;
use App\Domain\Delivery\Redeliverer;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Entregas por callback (fase F): falhas, dead-letter, detalhe das tentativas e reentrega manual. */
final class DeliveryController
{
    use PanelContext;

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(DeliveryStatus::class)],
            'event' => ['nullable', Rule::in([Delivery::EVENT_RESPONSE_READY, Delivery::EVENT_STATUS_CHANGED])],
        ]);
        $query = Delivery::query()->with('conversation')->orderByDesc('created_at');
        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        if (($filters['event'] ?? null) !== null) {
            $query->where('event', $filters['event']);
        }
        $page = $query->paginate(50)->withQueryString();
        $selected = is_string($request->query('ver')) ? Delivery::query()->find($request->query('ver')) : null;

        return Inertia::render('Deliveries/Index', [
            'deliveries' => [
                'data' => collect($page->items())->map(fn (Delivery $d) => self::row($d))->values(),
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
                'total' => $page->total(),
            ],
            'selected' => $selected !== null ? [
                ...self::row($selected),
                'payload' => $selected->payload,
                'attemptLog' => $selected->attemptsLog()->orderBy('created_at')->get()->map(fn (DeliveryAttempt $a) => [
                    'at' => $a->created_at->toIso8601String(), 'http' => $a->http_status, 'latencyMs' => $a->latency_ms,
                    'error' => $a->error, 'response' => $a->response_excerpt,
                ])->values(),
            ] : null,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'statuses' => array_map(fn (DeliveryStatus $s) => $s->value, DeliveryStatus::cases()),
            'dead' => Delivery::query()->where('status', DeliveryStatus::Dead)->count(),
            'canOperate' => $this->user($request)->canOperate(),
        ]);
    }

    public function redeliver(Request $request, string $delivery, Redeliverer $redeliverer, AuditLogger $audit): RedirectResponse
    {
        $this->ensureOperator($request);
        $model = Delivery::query()->findOrFail($delivery);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:200']])['reason'];
        $before = $model->status->value;
        try {
            $redeliverer->redeliver($model);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        $audit->log(AuditLogger::REDELIVER, $model, ['status' => $before], ['status' => 'pending'], $reason);

        return back()->with('status', 'Entrega reenfileirada.');
    }

    /** @return array<string, mixed> */
    public static function row(Delivery $d): array
    {
        return [
            'id' => $d->id,
            'conversationId' => $d->conversation_id,
            'conversationKey' => $d->relationLoaded('conversation') ? $d->conversation->conversation_key : null,
            'seq' => $d->delivery_seq,
            'event' => $d->event,
            'status' => $d->status->value,
            'attempts' => $d->attempts,
            'httpStatus' => $d->last_http_status,
            'error' => $d->last_error,
            'nextAttemptAt' => $d->next_attempt_at?->toIso8601String(),
            'deliveredAt' => $d->delivered_at?->toIso8601String(),
            'createdAt' => $d->created_at->toIso8601String(),
            'redeliverable' => in_array($d->status, Redeliverer::REDELIVERABLE, true),
        ];
    }
}
