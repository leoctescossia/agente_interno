<?php

namespace App\Http\Controllers\App;

use App\Domain\Panel\Models\AuditLog;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Auditoria das ações humanas (fase F, só admin): as do tenant atual e as globais (usuários).
 * Antes/depois podem ter dados pessoais: só vão ao navegador para quem pode revelá-los.
 */
final class AuditController
{
    use PanelContext;

    public function index(Request $request): Response
    {
        $this->ensureAdmin($request);
        $filters = $request->validate(['action' => ['nullable', 'string', 'max:60'], 'q' => ['nullable', 'string', 'max:120']]);
        $tenantId = $this->tenant()->id;
        $scope = fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('tenant_id', $tenantId)->orWhereNull('tenant_id'));

        $query = AuditLog::query()->tap($scope)->orderByDesc('created_at');
        if (($filters['action'] ?? null) !== null) {
            $query->where('action', $filters['action']);
        }
        if (($filters['q'] ?? null) !== null) {
            $query->where('actor', 'ilike', '%'.addcslashes($filters['q'], '%_\\').'%');
        }
        $page = $query->paginate(60)->withQueryString();
        $details = $this->user($request)->can_reveal_pii;

        return Inertia::render('Audit/Index', [
            'logs' => [
                'data' => collect($page->items())->map(fn (AuditLog $l) => [
                    'id' => $l->id,
                    'at' => $l->created_at->toIso8601String(),
                    'actor' => $l->actor,
                    'action' => $l->action,
                    'subject' => $l->subject_type !== null ? class_basename($l->subject_type) : null,
                    'subjectId' => $l->subject_id,
                    'reason' => $l->reason,
                    'ip' => $l->ip,
                    'before' => $details ? $l->before : null,
                    'after' => $details ? $l->after : null,
                ])->values(),
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
                'total' => $page->total(),
            ],
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
            'actions' => AuditLog::query()->tap($scope)->distinct()->orderBy('action')->pluck('action'),
            'details' => $details,
        ]);
    }
}
