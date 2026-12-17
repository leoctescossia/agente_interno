import { Link, router, usePage } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { PageHeader } from '@/components/data';
import { type Review, type ReviewAgent, SupervisionReviewCard, VERDICT } from '@/components/SupervisionReview';
import { Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';

interface Props {
    reviews: Review[];
    filters: { avaliacao?: string; supervisor?: string; agente?: string };
    supervisors: ReviewAgent[];
    agents: ReviewAgent[];
    stats: { reviews: number; grave: number; corrections: number; avgScore: number | null; broncas: number };
}

export default function SupervisionIndex({ reviews, filters, supervisors, agents, stats }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}`;
    const filter = (patch: Record<string, string | undefined>) =>
        router.get(`${base}/supervisao`, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v)), { preserveState: true });

    const tiles = [
        { label: 'Revisões', value: stats.reviews },
        { label: 'Nota média', value: stats.avgScore ?? '—' },
        { label: 'Casos graves', value: stats.grave },
        { label: 'Broncas', value: stats.broncas },
        { label: 'Correções enviadas', value: stats.corrections },
    ];

    return (
        <AppLayout
            title="Supervisão"
            header={<PageHeader title="Supervisão" subtitle="Supervisores e gerentes revisam os atendimentos, dão retornos aos agentes e corrigem informações erradas." />}
        >
            <div className="mx-auto max-w-4xl space-y-6 px-6 py-6">
                <section aria-label="Últimos 7 dias">
                    <h2 className="mb-2 text-xs font-medium text-faint uppercase">Últimos 7 dias</h2>
                    <dl className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                        {tiles.map((t) => (
                            <div key={t.label} className="rounded-2xl bg-surface-2 px-4 py-3">
                                <dt className="text-xs text-muted">{t.label}</dt>
                                <dd className="mt-1 text-xl font-semibold tabular-nums">{t.value}</dd>
                            </div>
                        ))}
                    </dl>
                </section>

                <div className="flex flex-wrap gap-2">
                    <Select className="h-9 w-48" value={filters.avaliacao ?? ''} onChange={(e) => filter({ avaliacao: e.target.value || undefined })}>
                        <option value="">Todas as avaliações</option>
                        {Object.entries(VERDICT).map(([k, v]) => (
                            <option key={k} value={k}>
                                {v.label}
                            </option>
                        ))}
                    </Select>
                    <Select className="h-9 w-56" value={filters.supervisor ?? ''} onChange={(e) => filter({ supervisor: e.target.value || undefined })}>
                        <option value="">Todos os supervisores</option>
                        {supervisors.map((a) => (
                            <option key={a.id} value={a.id}>
                                {a.name}
                            </option>
                        ))}
                    </Select>
                    <Select className="h-9 w-56" value={filters.agente ?? ''} onChange={(e) => filter({ agente: e.target.value || undefined })}>
                        <option value="">Retornos para qualquer agente</option>
                        {agents.map((a) => (
                            <option key={a.id} value={a.id}>
                                {a.name}
                            </option>
                        ))}
                    </Select>
                </div>

                {reviews.length === 0 ? (
                    <div className="flex flex-col items-center rounded-3xl border border-dashed border-line px-6 py-14 text-center">
                        <ShieldCheck className="size-8 text-faint" />
                        <p className="mt-3 text-sm text-muted">
                            {supervisors.length === 0 ? 'Nenhum agente de supervisão ainda.' : 'Nenhuma revisão com estes filtros.'}
                        </p>
                        {supervisors.length === 0 ? (
                            <Link href={`${base}/agentes`} className="mt-2 text-sm text-accent hover:underline">
                                Crie um agente do tipo “Supervisão e gestão” em Agentes
                            </Link>
                        ) : null}
                    </div>
                ) : null}

                <div className="space-y-6">
                    {reviews.map((r) => (
                        <SupervisionReviewCard key={r.id} review={r} />
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}
