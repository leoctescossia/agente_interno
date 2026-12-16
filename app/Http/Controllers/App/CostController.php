<?php

namespace App\Http\Controllers\App;

use App\Domain\Llm\Models\LlmCall;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Custos (fase F): por dia, por finalidade (agente) e por modelo, a partir de llm_calls. */
final class CostController
{
    use PanelContext;

    public function index(Request $request): Response
    {
        $request->validate(['dias' => ['nullable', 'integer', 'in:7,30,90']]);
        $days = $request->integer('dias') ?: 30;
        $since = now()->subDays($days)->startOfDay();
        $base = fn () => LlmCall::query()->where('created_at', '>=', $since);
        $timezone = (string) config('app.timezone');

        $daily = $base()->selectRaw("date_trunc('day', created_at at time zone ?) as dia, sum(coalesce(cost_micros, 0)) as custo, count(*) as chamadas", [$timezone])
            ->groupBy('dia')->orderBy('dia')->get()
            ->map(fn ($r) => ['day' => substr((string) $r->getAttribute('dia'), 0, 10), 'costMicros' => (int) $r->getAttribute('custo'), 'calls' => (int) $r->getAttribute('chamadas')])->values();

        $group = fn (string $column) => $base()->select($column.' as chave')
            ->selectRaw('sum(coalesce(cost_micros, 0)) as custo, count(*) as chamadas, sum(input_tokens) as entrada, sum(output_tokens) as saida, sum(case when cost_micros is null then 1 else 0 end) as sem_preco')
            ->groupBy($column)->orderByDesc(DB::raw('sum(coalesce(cost_micros, 0))'))->limit(30)->get()
            ->map(fn ($r) => [
                'key' => (string) $r->getAttribute('chave'),
                'costMicros' => (int) $r->getAttribute('custo'),
                'calls' => (int) $r->getAttribute('chamadas'),
                'inputTokens' => (int) $r->getAttribute('entrada'),
                'outputTokens' => (int) $r->getAttribute('saida'),
                'unpriced' => (int) $r->getAttribute('sem_preco'),
            ])->values();

        return Inertia::render('Costs/Index', [
            'days' => $days,
            'total' => (int) $base()->sum('cost_micros'),
            'calls' => $base()->count(),
            'daily' => $daily,
            'byPurpose' => $group('purpose'),
            'byModel' => $group('model'),
        ]);
    }
}
