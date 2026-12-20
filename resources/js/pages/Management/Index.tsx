import { Link, router, usePage } from '@inertiajs/react';
import { Briefcase, Cpu, FileText } from 'lucide-react';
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
    stats: {
        revisoes?: number;
        nota_media?: number | null;
        avaliacoes?: { grave?: number };
        propostas_descartadas?: { titulo: string; motivo: string }[];
        verificacao?: ModelCheck[];
        resumo?: Record<Situation, number>;
    } | null;
    focus: string | null;
    proposals: number;
    periodStart: string;
    periodEnd: string;
    modelLabel: string | null;
    costMicros: number | null;
    createdAt: string;
    manager: ReviewAgent;
}

type Situation = 'ok' | 'atencao' | 'grave';

/** Uma linha da verificação do especialista em modelos (D-161). */
interface ModelCheck {
    agente: string;
    agent_id: string;
    nome: string;
    nivel: string;
    modelo: string | null;
    contingencia: string | null;
    situacao: Situation;
    problemas: { nivel: 'grave' | 'atencao' | 'info'; codigo: string; texto: string }[];
    comentario: string | null;
    chamadas: number;
    erros: number;
    custo_micros: number;
}

const SITUATION: Record<Situation, { label: string; tone: 'success' | 'warning' | 'danger' }> = {
    ok: { label: 'ok', tone: 'success' },
    atencao: { label: 'atenção', tone: 'warning' },
    grave: { label: 'grave', tone: 'danger' },
};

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
                        <p className="mt-3 text-sm text-muted">Nenhum gerente ou especialista em modelos publicado ainda.</p>
                        <Link href={`/painel/${tenant!.slug}/agentes`} className="mt-2 text-sm text-accent hover:underline">
                            Crie um agente “Gerente” ou “Especialista em modelos” em Agentes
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
                        <Badge tone={r.trigger === 'repeticao' ? 'warning' : 'neutral'}>{r.stats?.verificacao ? `Verificação de modelos · ${TRIGGER[r.trigger].replace('Relatório ', '')}` : TRIGGER[r.trigger]}</Badge>
                        {r.stats?.resumo?.grave ? <Badge tone="danger">{r.stats.resumo.grave} grave(s)</Badge> : null}
                        {r.stats?.resumo?.atencao ? <Badge tone="warning">{r.stats.resumo.atencao} com atenção</Badge> : null}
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
                            {r.stats?.verificacao ? <ModelChecks rows={r.stats.verificacao} /> : null}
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

/** Agente por agente: o que o sistema conferiu e a avaliação do especialista. Os com problema primeiro. */
function ModelChecks({ rows }: { rows: ModelCheck[] }) {
    const { tenant } = usePage().props;
    const [all, setAll] = useState(false);
    const order: Record<Situation, number> = { grave: 0, atencao: 1, ok: 2 };
    const sorted = [...rows].sort((a, b) => order[a.situacao] - order[b.situacao] || a.nome.localeCompare(b.nome));
    const shown = all ? sorted : sorted.filter((r) => r.situacao !== 'ok');
    const okCount = rows.length - sorted.filter((r) => r.situacao !== 'ok').length;
    return (
        <div className="mt-5 space-y-2">
            <p className="flex items-center gap-1.5 text-xs font-medium text-muted">
                <Cpu className="size-3.5" /> Conferência por agente
            </p>
            {shown.length === 0 ? <p className="text-sm text-muted">Todos os {rows.length} agentes estão ok.</p> : null}
            {shown.map((r) => (
                <div key={r.agent_id} className="rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                        <Link href={`/painel/${tenant!.slug}/agentes/${r.agent_id}`} className="font-medium hover:underline">
                            {r.nome}
                        </Link>
                        <Badge tone={SITUATION[r.situacao].tone}>{SITUATION[r.situacao].label}</Badge>
                        <span className="text-xs text-muted">
                            {r.modelo ?? 'sem modelo'}
                            {r.contingencia ? ` · contingência ${r.contingencia}` : ''}
                        </span>
                        <span className="flex-1" />
                        <span className="text-xs text-faint">
                            {r.chamadas} chamada(s){r.erros > 0 ? `, ${r.erros} com erro` : ''} · {usd(r.custo_micros)}
                        </span>
                    </div>
                    {r.comentario ? <p className="mt-1.5 text-[13px]">{r.comentario}</p> : null}
                    {r.problemas.length > 0 ? (
                        <ul className="mt-1.5 space-y-0.5 text-xs text-muted">
                            {r.problemas.map((p) => (
                                <li key={p.codigo} className={cn(p.nivel === 'grave' && 'text-danger', p.nivel === 'atencao' && 'text-warning')}>
                                    · {p.texto}
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </div>
            ))}
            {okCount > 0 ? (
                <button type="button" onClick={() => setAll(!all)} className="text-xs text-accent hover:underline">
                    {all ? 'Mostrar só os que pedem atenção' : `Mostrar também os ${okCount} agente(s) ok`}
                </button>
            ) : null}
        </div>
    );
}
