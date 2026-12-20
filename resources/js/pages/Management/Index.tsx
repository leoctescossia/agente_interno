import { Link, router, usePage } from '@inertiajs/react';
import { Briefcase, FileText } from 'lucide-react';
import { useState } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { PageHeader } from '@/components/data';
import { type Proposal, ProposalCard, STATUS, type Status } from '@/components/ProposalCard';
import type { ReviewAgent } from '@/components/SupervisionReview';
import { Badge, Segmented } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, usd } from '@/lib/format';

interface Report {
    id: string;
    trigger: 'diario' | 'semanal' | 'repeticao' | 'manual';
    status: 'ok' | 'falhou';
    content: string | null;
    error: string | null;
    stats: { revisoes?: number; nota_media?: number | null; avaliacoes?: { grave?: number }; propostas_descartadas?: { titulo: string; motivo: string }[] } | null;
    focus: string | null;
    proposals: number;
    periodStart: string;
    periodEnd: string;
    modelLabel: string | null;
    costMicros: number | null;
    createdAt: string;
    manager: ReviewAgent;
}

interface Props {
    tab: 'propostas' | 'relatorios';
    status: Status;
    pendingCount: number;
    proposals: Proposal[];
    reports: Report[];
    managers: ReviewAgent[];
    canDecide: boolean;
}

const TRIGGER: Record<Report['trigger'], string> = { diario: 'Relatório diário', semanal: 'Relatório semanal', repeticao: 'Erro repetido', manual: 'Pedido manual' };

export default function ManagementIndex(props: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}/gestao`;
    const go = (params: Record<string, string>) => router.get(base, params, { preserveState: true, preserveScroll: true });

    return (
        <AppLayout title="Gestão" header={<PageHeader title="Gestão" subtitle="Gerentes e supervisores propõem mudanças no sistema. Nada muda sem a aprovação de uma pessoa." />}>
            <div className="mx-auto max-w-4xl space-y-6 px-6 py-6">
                <Segmented
                    value={props.tab}
                    onChange={(v) => go({ aba: v })}
                    options={[
                        { value: 'propostas', label: props.pendingCount > 0 ? `Propostas (${props.pendingCount} pendentes)` : 'Propostas' },
                        { value: 'relatorios', label: 'Relatórios' },
                    ]}
                />
                {props.managers.length === 0 ? (
                    <div className="flex flex-col items-center rounded-3xl border border-dashed border-line px-6 py-12 text-center">
                        <Briefcase className="size-8 text-faint" />
                        <p className="mt-3 text-sm text-muted">Nenhum gerente publicado ainda.</p>
                        <Link href={`/painel/${tenant!.slug}/agentes`} className="mt-2 text-sm text-accent hover:underline">
                            Crie um agente “Gerente” em Agentes
                        </Link>
                    </div>
                ) : null}
                {props.tab === 'propostas' ? <Proposals {...props} base={base} go={go} /> : <Reports reports={props.reports} />}
            </div>
        </AppLayout>
    );
}

function Proposals({ proposals, status, canDecide, base, go }: Props & { base: string; go: (p: Record<string, string>) => void }) {
    return (
        <div className="space-y-4">
            <div className="flex flex-wrap gap-1.5">
                {(Object.keys(STATUS) as Status[]).map((s) => (
                    <button
                        key={s}
                        type="button"
                        onClick={() => go({ aba: 'propostas', status: s })}
                        className={cn('rounded-full px-3 py-1 text-xs transition', s === status ? 'bg-surface-3 font-medium' : 'text-muted hover:bg-surface-2')}
                    >
                        {STATUS[s].label}
                    </button>
                ))}
            </div>
            {proposals.length === 0 ? <p className="py-10 text-center text-sm text-muted">Nenhuma proposta {STATUS[status].label.toLowerCase()}.</p> : null}
            {proposals.map((p) => (
                <ProposalCard key={p.id} proposal={p} canDecide={canDecide} base={base} />
            ))}
        </div>
    );
}

function Reports({ reports }: { reports: Report[] }) {
    const [open, setOpen] = useState<string | null>(reports[0]?.id ?? null);
    if (reports.length === 0) return <p className="py-10 text-center text-sm text-muted">Nenhum relatório ainda.</p>;
    return (
        <div className="space-y-3">
            {reports.map((r) => (
                <article key={r.id} className="rounded-3xl border border-line">
                    <button type="button" onClick={() => setOpen(open === r.id ? null : r.id)} className="flex w-full flex-wrap items-center gap-2 px-5 py-4 text-left">
                        <AgentAvatar shape={r.manager.shape} color={r.manager.color} size={28} />
                        <span className="text-sm font-semibold">{r.manager.name}</span>
                        <Badge tone={r.trigger === 'repeticao' ? 'warning' : 'neutral'}>{TRIGGER[r.trigger]}</Badge>
                        {r.focus ? <span className="text-xs text-muted">sobre {r.focus}</span> : null}
                        {r.status === 'falhou' ? <Badge tone="danger">falhou</Badge> : null}
                        {r.proposals > 0 ? <Badge tone="accent">{r.proposals} proposta(s)</Badge> : null}
                        <span className="flex-1" />
                        <span className="text-xs text-faint">
                            {dateTime(r.createdAt)}
                            {r.costMicros !== null ? ` · ${usd(r.costMicros)}` : ''}
                        </span>
                    </button>
                    {open === r.id ? (
                        <div className="border-t border-line px-5 py-4">
                            <p className="mb-3 flex items-center gap-1.5 text-xs text-muted">
                                <FileText className="size-3.5" /> Período: {dateTime(r.periodStart)} a {dateTime(r.periodEnd)}
                                {r.modelLabel ? ` · ${r.modelLabel}` : ''}
                            </p>
                            {r.status === 'falhou' ? (
                                <p className="text-sm text-danger">{r.error}</p>
                            ) : (
                                <div className="text-sm leading-relaxed whitespace-pre-wrap">{r.content}</div>
                            )}
                            {r.stats?.propostas_descartadas?.length ? (
                                <div className="mt-4 rounded-2xl bg-surface-2 px-4 py-3 text-xs text-muted">
                                    <p className="font-medium">Propostas descartadas pelo sistema</p>
                                    {r.stats.propostas_descartadas.map((d, i) => (
                                        <p key={i}>
                                            · {d.titulo || '(sem título)'}: {d.motivo}
                                        </p>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                    ) : null}
                </article>
            ))}
        </div>
    );
}
