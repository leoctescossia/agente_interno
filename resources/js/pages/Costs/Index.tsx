import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader, Table, Td } from '@/components/data';
import { Segmented } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { tokens, usd } from '@/lib/format';

interface Group {
    key: string;
    costMicros: number;
    calls: number;
    inputTokens: number;
    outputTokens: number;
    unpriced: number;
}

interface Props {
    days: number;
    total: number;
    calls: number;
    daily: { day: string; costMicros: number; calls: number }[];
    byPurpose: Group[];
    byModel: Group[];
}

function dayLabel(day: string): string {
    const [, m, d] = day.split('-');
    return `${d}/${m}`;
}

/** Uma série (custo por dia): um só tom, sem legenda; tooltip por barra; a tabela abaixo serve de visão em texto. */
function DailyChart({ daily, days }: { daily: Props['daily']; days: number }) {
    const [hover, setHover] = useState<number | null>(null);
    const byDay = new Map(daily.map((d) => [d.day, d]));
    const series = Array.from({ length: days }, (_, i) => {
        const date = new Date();
        date.setDate(date.getDate() - (days - 1 - i));
        const key = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
        return byDay.get(key) ?? { day: key, costMicros: 0, calls: 0 };
    });
    const max = Math.max(1, ...series.map((d) => d.costMicros));
    const current = hover !== null ? series[hover] : null;

    return (
        <div className="rounded-3xl border border-line p-5">
            <div className="mb-4 flex items-baseline justify-between">
                <h2 className="text-sm font-semibold">Custo por dia</h2>
                <span className="text-xs text-muted">{current ? `${dayLabel(current.day)} · ${usd(current.costMicros)} · ${current.calls} chamadas` : `máximo ${usd(max)}`}</span>
            </div>
            <div className="flex h-44 items-end gap-[2px] border-b border-line" role="img" aria-label="Custo por dia">
                {series.map((d, i) => (
                    <div
                        key={d.day}
                        className="flex h-full flex-1 cursor-default items-end"
                        onMouseEnter={() => setHover(i)}
                        onMouseLeave={() => setHover(null)}
                        title={`${dayLabel(d.day)}: ${usd(d.costMicros)} (${d.calls} chamadas)`}
                    >
                        <div
                            className="w-full rounded-t-[4px] bg-accent transition-opacity"
                            style={{ height: `${(d.costMicros / max) * 100}%`, minHeight: d.costMicros > 0 ? 2 : 0, opacity: hover === null || hover === i ? 1 : 0.45 }}
                        />
                    </div>
                ))}
            </div>
            <div className="mt-1 flex justify-between text-[11px] text-faint">
                <span>{dayLabel(series[0].day)}</span>
                <span>{dayLabel(series[series.length - 1].day)}</span>
            </div>
        </div>
    );
}

function Ranked({ title, rows }: { title: string; rows: Group[] }) {
    const max = Math.max(1, ...rows.map((r) => r.costMicros));
    return (
        <div className="rounded-3xl border border-line">
            <div className="border-b border-line px-4 py-3 text-sm font-semibold">{title}</div>
            <Table head={['', 'Custo', 'Chamadas', 'Entrada', 'Saída']}>
                {rows.map((r) => (
                    <tr key={r.key}>
                        <Td className="w-[45%]">
                            <div className="truncate text-sm">{r.key}</div>
                            <div className="mt-1 h-1.5 rounded-full bg-surface-2">
                                <div className="h-1.5 rounded-full bg-accent" style={{ width: `${(r.costMicros / max) * 100}%` }} />
                            </div>
                            {r.unpriced > 0 ? <div className="mt-1 text-[11px] text-warning">{r.unpriced} chamada(s) sem preço cadastrado</div> : null}
                        </Td>
                        <Td className="whitespace-nowrap">{usd(r.costMicros)}</Td>
                        <Td className="text-muted">{r.calls}</Td>
                        <Td className="text-muted">{tokens(r.inputTokens)}</Td>
                        <Td className="text-muted">{tokens(r.outputTokens)}</Td>
                    </tr>
                ))}
            </Table>
            {rows.length === 0 ? <p className="p-4 text-sm text-muted">Sem chamadas no período.</p> : null}
        </div>
    );
}

export default function CostsIndex({ days, total, calls, daily, byPurpose, byModel }: Props) {
    const { tenant } = usePage().props;
    return (
        <AppLayout
            title="Custos"
            header={
                <PageHeader title="Custos" subtitle="Chamadas aos modelos (agentes, geração de prompt, mídia e embeddings). Sem preço cadastrado, o custo não entra.">
                    <Segmented
                        value={String(days)}
                        onChange={(v) => router.get(`/painel/${tenant?.slug}/custos`, { dias: v }, { preserveState: true })}
                        options={[
                            { value: '7', label: '7 dias' },
                            { value: '30', label: '30 dias' },
                            { value: '90', label: '90 dias' },
                        ]}
                    />
                </PageHeader>
            }
        >
            <div className="space-y-6 p-6">
                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="rounded-3xl border border-line p-5">
                        <div className="text-xs text-muted">Total no período</div>
                        <div className="mt-1 text-2xl font-semibold">{usd(total)}</div>
                    </div>
                    <div className="rounded-3xl border border-line p-5">
                        <div className="text-xs text-muted">Chamadas</div>
                        <div className="mt-1 text-2xl font-semibold">{calls.toLocaleString('pt-BR')}</div>
                    </div>
                    <div className="rounded-3xl border border-line p-5">
                        <div className="text-xs text-muted">Média por dia</div>
                        <div className="mt-1 text-2xl font-semibold">{usd(Math.round(total / days))}</div>
                    </div>
                </div>
                <DailyChart daily={daily} days={days} />
                <div className="grid gap-6 xl:grid-cols-2">
                    <Ranked title="Por finalidade (agente)" rows={byPurpose} />
                    <Ranked title="Por modelo" rows={byModel} />
                </div>
            </div>
        </AppLayout>
    );
}
