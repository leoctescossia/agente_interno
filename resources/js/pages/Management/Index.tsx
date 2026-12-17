import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRight, Briefcase, Check, FileText, X } from 'lucide-react';
import { useState } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { PageHeader } from '@/components/data';
import type { ReviewAgent } from '@/components/SupervisionReview';
import { Badge, Button, Segmented, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, usd } from '@/lib/format';

type Status = 'pendente' | 'aplicada' | 'aceita' | 'recusada' | 'obsoleta';

interface Proposal {
    id: string;
    kind: 'prompt' | 'modelo' | 'conhecimento' | 'parametro' | 'fluxo' | 'ativar_fluxo';
    status: Status;
    title: string;
    rationale: string;
    payload: Record<string, unknown>;
    before: Record<string, unknown> | null;
    diff: { op: ' ' | '-' | '+'; line: string }[] | null;
    result: { mensagem?: string; document_id?: string } | null;
    decidedBy: string | null;
    decidedAt: string | null;
    decisionNote: string | null;
    createdAt: string;
    manager: ReviewAgent;
    target: ReviewAgent | null;
}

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

const KIND: Record<Proposal['kind'], string> = {
    prompt: 'Ajuste de prompt',
    modelo: 'Troca de modelo',
    conhecimento: 'Item na base de conhecimento',
    parametro: 'Parâmetro do fluxo',
    fluxo: 'Mudança no fluxo',
    ativar_fluxo: 'Ativar fluxo do gerente',
};

const STATUS: Record<Status, { label: string; tone: 'warning' | 'success' | 'accent' | 'danger' | 'neutral' }> = {
    pendente: { label: 'Pendentes', tone: 'warning' },
    aplicada: { label: 'Aplicadas', tone: 'success' },
    aceita: { label: 'Aceitas', tone: 'accent' },
    recusada: { label: 'Recusadas', tone: 'danger' },
    obsoleta: { label: 'Obsoletas', tone: 'neutral' },
};

const TRIGGER: Record<Report['trigger'], string> = { diario: 'Relatório diário', semanal: 'Relatório semanal', repeticao: 'Erro repetido', manual: 'Pedido manual' };

export default function ManagementIndex(props: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}/gestao`;
    const go = (params: Record<string, string>) => router.get(base, params, { preserveState: true, preserveScroll: true });

    return (
        <AppLayout
            title="Gestão"
            header={<PageHeader title="Gestão" subtitle="Gerentes analisam a operação e propõem mudanças no sistema. Nada muda sem a aprovação de uma pessoa." />}
        >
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

function ProposalCard({ proposal: p, canDecide, base }: { proposal: Proposal; canDecide: boolean; base: string }) {
    const { tenant } = usePage().props;
    const [editing, setEditing] = useState(false);
    const [prompt, setPrompt] = useState(String(p.payload.prompt ?? ''));
    const [content, setContent] = useState(String(p.payload.content ?? ''));
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const pending = p.status === 'pendente';

    const decide = (action: 'aprovar' | 'recusar') => {
        setBusy(true);
        const data: Record<string, string> = { note };
        if (action === 'aprovar' && editing && p.kind === 'prompt') data.prompt = prompt;
        if (action === 'aprovar' && editing && p.kind === 'conhecimento') data.content = content;
        router.post(`${base}/propostas/${p.id}/${action}`, data, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    return (
        <article className="rounded-3xl border border-line p-5">
            <header className="flex flex-wrap items-center gap-2">
                <AgentAvatar shape={p.manager.shape} color={p.manager.color} size={28} />
                <span className="text-sm font-semibold">{p.manager.name}</span>
                <Badge tone="accent">{KIND[p.kind]}</Badge>
                {p.target ? (
                    <span className="inline-flex items-center gap-1.5 text-xs text-muted">
                        para <AgentAvatar shape={p.target.shape} color={p.target.color} size={16} /> {p.target.name}
                    </span>
                ) : null}
                <span className="flex-1" />
                <span className="text-xs text-faint">{dateTime(p.createdAt)}</span>
            </header>
            <h3 className="mt-3 text-base font-semibold">{p.title}</h3>
            <p className="mt-1 text-sm whitespace-pre-wrap text-muted">{p.rationale}</p>

            <div className="mt-4">
                {p.kind === 'prompt' ? (
                    editing ? (
                        <Textarea rows={16} className="font-mono text-[13px]" value={prompt} onChange={(e) => setPrompt(e.target.value)} />
                    ) : (
                        <Diff lines={p.diff ?? []} title={`Prompt: versão ${String(p.before?.version ?? '?')} → proposta`} />
                    )
                ) : null}
                {p.kind === 'modelo' ? (
                    <div className="flex flex-wrap items-center gap-2 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        <span className="text-muted line-through">{String(p.before?.model_label ?? '—')}</span>
                        <ArrowRight className="size-4 text-faint" />
                        <span className="font-medium">{String(p.payload.model_label ?? '')}</span>
                        {p.payload.fallback_label ? <span className="text-xs text-muted">· contingência: {String(p.payload.fallback_label)}</span> : null}
                    </div>
                ) : null}
                {p.kind === 'conhecimento' ? (
                    <div className="rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        <p className="font-medium">
                            {String(p.payload.title)} <span className="font-mono text-xs text-faint">{String(p.payload.category)}</span>
                        </p>
                        {editing ? (
                            <Textarea rows={8} className="mt-2 bg-surface" value={content} onChange={(e) => setContent(e.target.value)} />
                        ) : (
                            <p className="mt-1.5 whitespace-pre-wrap">{String(p.payload.content)}</p>
                        )}
                    </div>
                ) : null}
                {p.kind === 'parametro' ? (
                    <div className="flex flex-wrap items-center gap-2 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        <code className="text-xs">{String(p.payload.parametro)}</code>
                        <span className="text-muted line-through">{JSON.stringify(p.before?.valor ?? null)}</span>
                        <ArrowRight className="size-4 text-faint" />
                        <span className="font-medium">{JSON.stringify(p.payload.valor)}</span>
                    </div>
                ) : null}
                {p.kind === 'fluxo' ? <p className="rounded-2xl bg-surface-2 px-4 py-3 text-sm whitespace-pre-wrap">{String(p.payload.descricao)}</p> : null}
                {p.kind === 'ativar_fluxo' ? (
                    <div className="flex flex-wrap items-center gap-2 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        <span className="text-muted line-through">{String(p.before?.nome ?? 'nenhum fluxo ativo')}</span>
                        <ArrowRight className="size-4 text-faint" />
                        <Link href={`/painel/${tenant!.slug}/fluxos/${String(p.payload.workflow_id)}`} className="font-medium text-accent hover:underline">
                            {String(p.payload.nome)}
                        </Link>
                        <span className="text-xs text-muted">· abra no editor para revisar antes de aprovar</span>
                    </div>
                ) : null}
            </div>

            {pending && canDecide ? (
                <div className="mt-4 space-y-2">
                    <Textarea rows={2} placeholder="Comentário (opcional; o gerente vê o motivo de uma recusa)" value={note} onChange={(e) => setNote(e.target.value)} />
                    <div className="flex flex-wrap items-center justify-end gap-2">
                        {p.kind === 'prompt' || p.kind === 'conhecimento' ? (
                            <Button variant="ghost" size="sm" onClick={() => setEditing(!editing)}>
                                {editing ? 'Ver diferenças' : 'Editar antes de aprovar'}
                            </Button>
                        ) : null}
                        <Button variant="secondary" size="sm" disabled={busy} onClick={() => decide('recusar')}>
                            <X className="size-4" /> Recusar
                        </Button>
                        <Button size="sm" disabled={busy} onClick={() => decide('aprovar')}>
                            <Check className="size-4" /> {p.kind === 'fluxo' ? 'Aceitar (faço no editor)' : 'Aprovar e aplicar'}
                        </Button>
                    </div>
                </div>
            ) : null}
            {!pending ? (
                <p className="mt-4 text-xs text-muted">
                    <Badge tone={STATUS[p.status].tone}>{p.status}</Badge> {p.decidedBy ? `por ${p.decidedBy}` : ''} {p.decidedAt ? `em ${dateTime(p.decidedAt)}` : ''}
                    {p.result?.mensagem ? ` · ${p.result.mensagem}` : ''}
                    {p.decisionNote ? ` · “${p.decisionNote}”` : ''}
                    {p.result?.document_id ? (
                        <Link href={`/painel/${tenant!.slug}/conhecimento/${p.result.document_id}`} className="ml-1 text-accent hover:underline">
                            abrir na base
                        </Link>
                    ) : null}
                </p>
            ) : null}
        </article>
    );
}

function Diff({ lines, title }: { lines: { op: ' ' | '-' | '+'; line: string }[]; title: string }) {
    return (
        <section className="rounded-2xl border border-line">
            <div className="border-b border-line px-4 py-2 text-xs font-medium text-muted">{title}</div>
            <pre className="scroll-thin max-h-[420px] overflow-auto p-3 font-mono text-[12px] leading-relaxed">
                {lines.map((l, i) => (
                    <div key={i} className={cn('px-2 whitespace-pre-wrap', l.op === '+' && 'bg-success/12 text-success', l.op === '-' && 'bg-danger/10 text-danger line-through')}>
                        {l.op} {l.line}
                    </div>
                ))}
            </pre>
        </section>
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
