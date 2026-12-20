import { Link, usePage } from '@inertiajs/react';
import { Activity, AlertTriangle, ArrowUp, BadgeCheck, FileText, Loader2, Paperclip, Plus, Square, Workflow, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { type ConversationCost, ConversationCostTotal, MessageCost } from '@/components/CostNote';
import { type Review, SupervisionReviewCard, VERDICT } from '@/components/SupervisionReview';
import { Badge, Button, IconButton } from '@/components/ui';
import { cn } from '@/lib/cn';
import { dateTime } from '@/lib/format';
import { postForm, sendJson } from '@/lib/http';
import { attachmentProblem } from '@/lib/upload';

interface FlowState {
    conversationKey: string;
    conversationId: string | null;
    messages: {
        id: string;
        direction: 'in' | 'out';
        text: string;
        image?: string | null;
        at: string;
        attachments: { id: string; kind: string; name: string | null; status: string; problem: string | null }[];
    }[];
    etapa: string | null;
    costs?: ConversationCost | null;
    waiting: boolean;
    lastError: string | null;
    executionId: string | null;
    executionStatus: string | null;
    flow: { id: string; name: string; version: number; includesAgent: boolean } | null;
    reviews?: (Review & { messageId: string | null })[];
    reviewPending?: boolean;
}

const ATTACHMENT_STATUS: Record<string, string> = {
    pending: 'recebido',
    stored: 'guardado',
    processing: 'lendo…',
    analyzed: 'lido',
    rejected: 'recusado',
    failed: 'falhou',
};

/** A conversa guardada neste navegador; um valor inválido (de um envio que falhou) é ignorado. */
function savedKey(storageKey: string): string | null {
    const value = window.localStorage.getItem(storageKey);
    return value && /^simulador:[a-z0-9]{12}$/.test(value) ? value : null;
}

/**
 * Conversa de teste pelo fluxo ativo: a mensagem segue o caminho de um cliente real (nó de mídia,
 * agentes publicados, supervisão) e cada resposta vira uma execução no histórico.
 */
export function FlowTestChat({ agent, url }: { agent: { id: string; name: string; shape: AgentShape; color: string }; url: string }) {
    const { tenant } = usePage().props;
    const storageKey = `ane.teste.fluxo.${agent.id}`;
    const [key, setKey] = useState<string | null>(() => (typeof window === 'undefined' ? null : savedKey(storageKey)));
    const [state, setState] = useState<FlowState | null>(null);
    const [draft, setDraft] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const endRef = useRef<HTMLDivElement>(null);
    const waiting = sending || (state !== null && (state.waiting || state.executionStatus === 'running'));

    const load = async (k: string) => {
        const { ok, data } = await sendJson<FlowState>('GET', `${url}/testes-fluxo/${encodeURIComponent(k)}`);
        if (ok) setState(data);
    };
    useEffect(() => {
        if (key) void load(key);
        else void load('simulador:000000000000');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, agent.id]);
    // Enquanto o fluxo trabalha (mídia, agentes), consulta a cada 2 s.
    useEffect(() => {
        if (!waiting || !key) return;
        const timer = window.setInterval(() => void load(key), 2000);
        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [waiting, key]);
    // Revisão da supervisão a caminho: consulta a cada 3 s até ela chegar.
    const reviewPending = !waiting && (state?.reviewPending ?? false);
    useEffect(() => {
        if (!reviewPending || !key) return;
        const timer = window.setInterval(() => void load(key), 3000);
        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [reviewPending, key]);
    // Revisões num painel ao lado (mesma escolha salva da conversa direta).
    const reviews = state?.reviews ?? [];
    const [showPanel, setShowPanel] = useState(() => (typeof window === 'undefined' ? true : window.localStorage.getItem('ane.teste.painelSupervisao') !== '0'));
    const [focused, setFocused] = useState<string | null>(null);
    const togglePanel = (value: boolean) => {
        setShowPanel(value);
        window.localStorage.setItem('ane.teste.painelSupervisao', value ? '1' : '0');
    };
    const focusReview = (id: string) => {
        togglePanel(true);
        setFocused(id);
        window.setTimeout(() => document.getElementById(`revisao-fluxo-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 50);
    };
    const hasSupervision = reviews.length > 0 || reviewPending;
    useEffect(() => {
        endRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [state?.messages.length, waiting]);

    const reset = () => {
        window.localStorage.removeItem(storageKey);
        setKey(null);
        setState((s) => (s ? { ...s, messages: [], costs: null, conversationId: null, executionId: null, lastError: null, waiting: false, etapa: null, reviews: [], reviewPending: false } : s));
    };

    const send = async () => {
        const text = draft.trim();
        if ((!text && !file) || waiting) return;
        const problem = attachmentProblem(file);
        if (problem) {
            setError(problem);
            return;
        }
        const body = new FormData();
        if (key) body.append('chave', key);
        body.append('text', text);
        if (file) body.append('file', file);
        setSending(true);
        setError(null);
        setStoppedNote(false);
        const { ok, data } = await postForm<FlowState & { message?: string; errors?: Record<string, string[]> }>(`${url}/testes-fluxo`, body);
        setSending(false);
        if (!ok) {
            setError(Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'Falha ao enviar.');
            return;
        }
        setDraft('');
        setFile(null);
        if (fileRef.current) fileRef.current.value = '';
        window.localStorage.setItem(storageKey, data.conversationKey);
        setKey(data.conversationKey);
        setState(data);
    };

    // Parar: se o fluxo ainda espera (mensagens ou anexos), descarta na hora; se já roda, para no próximo passo.
    const [stopping, setStopping] = useState(false);
    const [stoppedNote, setStoppedNote] = useState(false);
    const stop = async () => {
        if (!key) return;
        setStopping(true);
        const { ok, data } = await sendJson<FlowState>('POST', `${url}/testes-fluxo/${encodeURIComponent(key)}/parar`);
        if (ok) setState(data);
        setStoppedNote(true);
        setStopping(false);
    };
    useEffect(() => {
        if (!waiting) setStopping(false);
    }, [waiting]);

    const flow = state?.flow ?? null;

    return (
        <div className="flex h-full flex-col">
            <div className="flex flex-wrap items-center gap-2 border-b border-line px-6 py-2.5 text-xs text-muted">
                <Workflow className="size-4" />
                {flow ? (
                    <span>
                        Passando pelo fluxo ativo <b className="text-fg">{flow.name}</b> v{flow.version} · {agent.name} com o <b>rascunho</b>, os demais agentes com a versão
                        publicada · cada resposta vira uma execução
                    </span>
                ) : (
                    <span className="text-danger">Nenhum fluxo ativo publicado.</span>
                )}
                {flow && !flow.includesAgent ? <Badge tone="warning">{agent.name} não está neste fluxo</Badge> : null}
                {state?.etapa ? <Badge tone="accent">etapa {state.etapa}</Badge> : null}
                <span className="ml-auto flex items-center gap-3">
                    <ConversationCostTotal cost={state?.costs} />
                    {state?.executionId ? (
                        <Link href={`/painel/${tenant?.slug}/execucoes/${state.executionId}`} className="inline-flex items-center gap-1 text-accent hover:underline">
                            <Activity className="size-3.5" /> ver execução
                        </Link>
                    ) : null}
                    {hasSupervision ? (
                        <Button variant={showPanel ? 'secondary' : 'ghost'} size="sm" onClick={() => togglePanel(!showPanel)} title="Mostrar ou esconder as revisões">
                            <BadgeCheck className={cn('size-4', reviewPending && 'animate-pulse')} /> Supervisão{reviews.length > 0 ? ` (${reviews.length})` : ''}
                        </Button>
                    ) : null}
                    <Button variant="ghost" size="sm" onClick={reset} disabled={!key}>
                        <Plus className="size-4" /> Nova
                    </Button>
                </span>
            </div>
            <div className="flex min-h-0 flex-1">
                <div className="flex min-w-0 flex-1 flex-col">
                    <div className="scroll-thin flex-1 space-y-3 overflow-y-auto px-6 py-6">
                        {(state?.messages.length ?? 0) === 0 ? (
                            <div className="flex h-full flex-col items-center justify-center text-center">
                                <AgentAvatar shape={agent.shape} color={agent.color} size={72} />
                                <p className="mt-4 max-w-md text-sm text-muted">
                                    Escreva ou anexe como se fosse o cliente. A mensagem passa pelo fluxo ativo inteiro (leitura de imagem e PDF, agentes e supervisão) e cada
                                    resposta fica no histórico de execuções.
                                </p>
                            </div>
                        ) : null}
                        {state?.messages.map((m) => (
                            <div key={m.id} className={cn('flex flex-col gap-1', m.direction === 'in' ? 'items-end' : 'items-start')}>
                                {m.attachments.map((a) => (
                                    <span key={a.id} className="inline-flex max-w-[75%] items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1 text-xs">
                                        {a.kind === 'image' ? <Paperclip className="size-3.5" /> : <FileText className="size-3.5" />}
                                        <span className="truncate">{a.name ?? a.kind}</span>
                                        <span className={cn('text-faint', (a.status === 'rejected' || a.status === 'failed') && 'text-danger')}>
                                            · {ATTACHMENT_STATUS[a.status] ?? a.status}
                                            {a.problem ? ` · ${a.problem}` : ''}
                                        </span>
                                    </span>
                                ))}
                                {m.image ? (
                                    <a href={m.image} target="_blank" rel="noreferrer" className="block max-w-[60%] overflow-hidden rounded-3xl border border-line">
                                        <img src={m.image} alt="Imagem enviada pelo fluxo" className="max-h-80 w-full object-contain" />
                                    </a>
                                ) : null}
                                {m.text ? (
                                    <div
                                        className={cn(
                                            'max-w-[80%] rounded-3xl px-4 py-2.5 text-sm whitespace-pre-wrap',
                                            m.direction === 'in' ? 'bg-bubble-me text-bubble-me-fg' : 'bg-bubble',
                                        )}
                                    >
                                        {m.text}
                                    </div>
                                ) : null}
                                <span className="px-2 text-[11px] text-faint">{dateTime(m.at)}</span>
                                <MessageCost compact cost={state.costs?.byMessage[m.id]} />
                                {reviews
                                    .filter((r) => r.messageId === m.id)
                                    .map((r) => {
                                        const verdict = r.verdict ? VERDICT[r.verdict] : null;
                                        return (
                                            <button
                                                key={r.id}
                                                type="button"
                                                onClick={() => focusReview(r.id)}
                                                title="Ver a revisão no painel da supervisão"
                                                className={cn(
                                                    'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] text-muted hover:bg-surface-2',
                                                    verdict?.tone === 'danger' ? 'border-danger/40' : verdict?.tone === 'warning' ? 'border-warning/40' : 'border-line',
                                                )}
                                            >
                                                <BadgeCheck
                                                    className={cn(
                                                        'size-3',
                                                        verdict?.tone === 'danger' ? 'text-danger' : verdict?.tone === 'warning' ? 'text-warning' : 'text-success',
                                                    )}
                                                />
                                                {r.supervisor.name.split(',')[0]} ·{' '}
                                                {r.status === 'falhou' ? 'falhou' : `${verdict?.label ?? ''}${r.score !== null ? ` ${r.score}/10` : ''}`}
                                                {r.feedbacks.length > 0 ? ` · ${r.feedbacks.length} retorno${r.feedbacks.length > 1 ? 's' : ''}` : ''}
                                            </button>
                                        );
                                    })}
                            </div>
                        ))}
                        {waiting ? (
                            <div className="flex items-center gap-2 text-xs text-muted">
                                <Loader2 className="size-3.5 animate-spin" /> O fluxo está trabalhando (leitura de arquivos e agentes)…
                            </div>
                        ) : null}
                        {stoppedNote && !waiting ? <p className="text-xs text-muted">Execução parada: a resposta não foi enviada.</p> : null}
                        {waiting && stopping ? <p className="text-xs text-muted">Parando… a chamada ao modelo em andamento termina e nada mais roda.</p> : null}
                        {!waiting && state?.lastError && !stoppedNote ? (
                            <p className="flex items-center gap-1.5 text-xs text-danger">
                                <AlertTriangle className="size-3.5" /> Último turno falhou: {state.lastError}
                            </p>
                        ) : null}
                        <div ref={endRef} />
                    </div>
                    <form
                        className="p-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void send();
                        }}
                    >
                        {error ? <p className="mb-2 text-xs text-danger">{error}</p> : null}
                        {file ? (
                            <div className="mb-2 inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1 text-xs">
                                {file.type === 'application/pdf' ? <FileText className="size-3.5" /> : <Paperclip className="size-3.5" />}
                                <span className="max-w-60 truncate">{file.name}</span>
                                <button
                                    type="button"
                                    aria-label="Remover anexo"
                                    onClick={() => {
                                        setFile(null);
                                        if (fileRef.current) fileRef.current.value = '';
                                    }}
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>
                        ) : null}
                        <div className="flex items-end gap-2 rounded-[28px] border border-line bg-surface p-1.5 shadow-soft">
                            <input
                                ref={fileRef}
                                type="file"
                                hidden
                                accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif,application/pdf,audio/*,.ogg,.opus,.m4a"
                                onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                            />
                            <button
                                type="button"
                                aria-label="Anexar imagem, PDF ou áudio"
                                title="Anexar imagem, PDF ou áudio"
                                onClick={() => fileRef.current?.click()}
                                className="flex size-9 shrink-0 items-center justify-center rounded-full text-muted transition hover:bg-surface-2 hover:text-fg"
                            >
                                <Paperclip className="size-4" />
                            </button>
                            <textarea
                                rows={1}
                                value={draft}
                                onChange={(e) => setDraft(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && !e.shiftKey) {
                                        e.preventDefault();
                                        void send();
                                    }
                                }}
                                placeholder="Mensagem do cliente (pelo fluxo ativo)"
                                className="max-h-40 min-h-9 flex-1 resize-none bg-transparent py-2 text-sm outline-none placeholder:text-faint"
                            />
                            {waiting && key ? (
                                <button
                                    type="button"
                                    onClick={() => void stop()}
                                    disabled={stopping}
                                    aria-label="Parar execução"
                                    title="Parar execução"
                                    className="flex size-9 items-center justify-center rounded-full bg-bubble-me text-bubble-me-fg transition disabled:opacity-50"
                                >
                                    {stopping ? <Loader2 className="size-4 animate-spin" /> : <Square className="size-3.5 fill-current" />}
                                </button>
                            ) : (
                                <button
                                    type="submit"
                                    disabled={(!draft.trim() && !file) || waiting}
                                    aria-label="Enviar"
                                    className="flex size-9 items-center justify-center rounded-full bg-bubble-me text-bubble-me-fg transition disabled:opacity-30"
                                >
                                    <ArrowUp className="size-4" />
                                </button>
                            )}
                        </div>
                    </form>
                </div>
                {showPanel && hasSupervision ? (
                    <aside className="scroll-thin flex w-[380px] shrink-0 flex-col overflow-y-auto border-l border-line">
                        <div className="sticky top-0 z-10 flex items-center gap-2 border-b border-line bg-bg/95 px-4 py-2.5 backdrop-blur">
                            <BadgeCheck className="size-4 text-muted" />
                            <span className="flex-1 text-sm font-semibold">Supervisão desta conversa</span>
                            <IconButton label="Esconder painel" onClick={() => togglePanel(false)} className="border-0">
                                <X className="size-4" />
                            </IconButton>
                        </div>
                        <div className="space-y-4 p-4">
                            {reviewPending ? (
                                <p className="flex items-center gap-1.5 text-xs text-muted">
                                    <BadgeCheck className="size-3.5 animate-pulse" /> Revisando a última resposta…
                                </p>
                            ) : null}
                            {[...reviews].reverse().map((r) => {
                                const reviewed = state?.messages.find((x) => x.id === r.messageId);
                                return (
                                    <div
                                        key={r.id}
                                        id={`revisao-fluxo-${r.id}`}
                                        className={cn('rounded-3xl border p-3 transition', focused === r.id ? 'border-accent ring-2 ring-accent/30' : 'border-line')}
                                    >
                                        {reviewed ? <p className="mb-2 line-clamp-2 border-l-2 border-line pl-2 text-xs text-faint italic">{reviewed.text}</p> : null}
                                        <SupervisionReviewCard review={r} showExecution />
                                    </div>
                                );
                            })}
                        </div>
                    </aside>
                ) : null}
            </div>
        </div>
    );
}
