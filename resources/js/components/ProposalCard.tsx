import { Link, router, usePage } from '@inertiajs/react';
import { ArrowRight, Check, X } from 'lucide-react';
import { useState } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import type { ReviewAgent } from '@/components/SupervisionReview';
import { Badge, Button, Textarea } from '@/components/ui';
import { cn } from '@/lib/cn';
import { dateTime } from '@/lib/format';

export type Status = 'pendente' | 'aplicada' | 'aceita' | 'recusada' | 'obsoleta';

export interface Proposal {
    id: string;
    kind: 'prompt' | 'modelo' | 'conhecimento' | 'parametro' | 'fluxo' | 'ativar_fluxo' | 'orientacao';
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
    alertId: string | null;
    createdAt: string;
    manager: ReviewAgent;
    target: ReviewAgent | null;
}

const KIND: Record<Proposal['kind'], string> = {
    prompt: 'Ajuste de prompt',
    modelo: 'Troca de modelo',
    conhecimento: 'Item na base de conhecimento',
    parametro: 'Parâmetro do fluxo',
    fluxo: 'Mudança no fluxo',
    ativar_fluxo: 'Ativar fluxo do gerente',
    orientacao: 'Retirar orientação',
};

export const STATUS: Record<Status, { label: string; tone: 'warning' | 'success' | 'accent' | 'danger' | 'neutral' }> = {
    pendente: { label: 'Pendentes', tone: 'warning' },
    aplicada: { label: 'Aplicadas', tone: 'success' },
    aceita: { label: 'Aceitas', tone: 'accent' },
    recusada: { label: 'Recusadas', tone: 'danger' },
    obsoleta: { label: 'Obsoletas', tone: 'neutral' },
};

/** Uma proposta de mudança, com aprovar e recusar. `base` é o endereço da Gestão. */
export function ProposalCard({ proposal: p, canDecide, base, showAlert = true }: { proposal: Proposal; canDecide: boolean; base: string; showAlert?: boolean }) {
    const { tenant } = usePage().props;
    const [editing, setEditing] = useState(false);
    const [prompt, setPrompt] = useState(String(p.payload.prompt ?? ''));
    const [content, setContent] = useState(String(p.payload.content ?? ''));
    const [full, setFull] = useState(false);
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
            {showAlert && p.alertId ? (
                <Link href={`/painel/${tenant!.slug}/alertas/${p.alertId}`} className="mt-1 inline-block text-sm text-accent hover:underline">
                    Ver os delírios que motivaram esta correção
                </Link>
            ) : null}

            <div className="mt-4">
                {p.kind === 'prompt' ? (
                    editing ? (
                        <Textarea rows={16} className="font-mono text-[13px]" value={prompt} onChange={(e) => setPrompt(e.target.value)} />
                    ) : p.payload.trechos && !full ? (
                        <Excerpts items={p.payload.trechos as Excerpt[]} />
                    ) : (
                        <Diff lines={p.diff ?? []} title={`Prompt: versão ${String(p.before?.version ?? '?')} → proposta`} />
                    )
                ) : null}
                {p.kind === 'prompt' && p.payload.trechos && !editing ? (
                    <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted">
                        <button type="button" className="text-accent hover:underline" onClick={() => setFull(!full)}>
                            {full ? 'Ver só os trechos que mudam' : 'Ver no prompt inteiro'}
                        </button>
                        {p.payload.mexe_em_fixo ? <span>Altera uma regra fixa do prompt: confira com atenção.</span> : null}
                    </div>
                ) : null}
                {p.kind === 'modelo' ? (
                    <div className="flex flex-wrap items-center gap-2 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        <span className="text-muted line-through">{String(p.before?.model_label ?? '—')}</span>
                        <Price value={p.before?.preco} />
                        <ArrowRight className="size-4 text-faint" />
                        <span className="font-medium">{String(p.payload.model_label ?? '')}</span>
                        <Price value={p.payload.preco} />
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
                {p.kind === 'orientacao' ? (
                    <ul className="space-y-2">
                        {(p.payload.orientacoes as { id: string; texto: string; em: string }[]).map((o) => (
                            <li key={o.id} className="rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                                <p className="whitespace-pre-wrap">{o.texto}</p>
                                <p className="mt-1 text-xs text-muted">Orientação de {dateTime(o.em)}</p>
                            </li>
                        ))}
                    </ul>
                ) : null}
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
                    <Textarea rows={2} placeholder="Comentário (opcional; quem propôs vê o motivo de uma recusa)" value={note} onChange={(e) => setNote(e.target.value)} />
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

interface Excerpt {
    trecho_atual: string;
    trecho_novo: string;
}

/** Só o que muda no prompt: como está e como fica. */
function Excerpts({ items }: { items: Excerpt[] }) {
    return (
        <div className="space-y-3">
            {items.map((t, i) => (
                <div key={i} className="grid gap-px overflow-hidden rounded-2xl border border-line bg-line text-sm md:grid-cols-2">
                    <div className="bg-surface px-4 py-3">
                        <p className="text-xs font-medium text-danger">Como está</p>
                        <p className="mt-1 whitespace-pre-wrap">{t.trecho_atual}</p>
                    </div>
                    <div className="bg-surface px-4 py-3">
                        <p className="text-xs font-medium text-success">Como fica</p>
                        <p className="mt-1 whitespace-pre-wrap">{t.trecho_novo || 'O trecho é removido.'}</p>
                    </div>
                </div>
            ))}
        </div>
    );
}

/** Preço por milhão de tokens, para comparar os modelos antes de aprovar. */
function Price({ value }: { value: unknown }) {
    if (!value || typeof value !== 'object') return null;
    const { entrada, saida } = value as { entrada: number; saida: number };
    const dollars = (v: number) => (v / 1_000_000).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return (
        <span className="text-xs text-muted">
            US$ {dollars(entrada)} entrada / {dollars(saida)} saída por milhão
        </span>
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
