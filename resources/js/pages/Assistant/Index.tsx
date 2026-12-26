import { router, usePage } from '@inertiajs/react';
import { AlertTriangle, ArrowUp, Check, ChevronDown, Loader2, Plus, Sparkles, Square, Trash2, Wrench, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Badge, Button, IconButton, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, usd } from '@/lib/format';
import { postJson, sendJson } from '@/lib/http';

interface Action {
    tipo: 'publicar_agente' | 'publicar_fluxo' | 'ativar_fluxo';
    alvo: string;
    rotulo: string;
    resumo?: string;
    status: 'pendente' | 'feita' | 'descartada' | 'falhou';
    resultado?: string;
}

interface Message {
    id: string;
    role: 'user' | 'assistant' | 'tool' | 'evento';
    text: string | null;
    toolCalls: { id: string; name: string; arguments: Record<string, unknown> }[] | null;
    toolName: string | null;
    toolCallId: string | null;
    isError: boolean;
    action: Action | null;
    createdAt: string;
}

interface ThreadState {
    id: string;
    title: string;
    status: 'livre' | 'trabalhando' | 'falhou';
    error: string | null;
    modelId: string | null;
    costMicros: number;
    messages: Message[];
}

interface Props {
    threads: { id: string; title: string; status: string; updatedAt: string }[];
    selected: ThreadState | null;
    models: { id: string; label: string; connection: string; plan: boolean }[];
    defaultModelId: string | null;
}

const TOOL_LABEL: Record<string, string> = {
    listar_agentes: 'Leu a lista de agentes',
    ver_agente: 'Leu um agente',
    listar_modelos: 'Leu os modelos',
    criar_agente: 'Criou um agente (rascunho)',
    editar_agente: 'Editou o rascunho de um agente',
    ver_fluxo: 'Leu um fluxo',
    salvar_fluxo: 'Salvou o rascunho de um fluxo',
    buscar_base: 'Buscou na base de conhecimento',
    buscar_conversas: 'Procurou conversas',
    ver_conversa: 'Leu uma conversa',
    pedir_confirmacao: 'Pediu sua confirmação',
};

const EXAMPLES = [
    'Monte um fluxo de pós-venda: a Clara recebe, consulta a base e passa para o Especialista quando for problema técnico.',
    'Reescreva o prompt da Clara para ela sempre confirmar o nome do cliente antes de seguir.',
    'Troque o modelo do Especialista por um mais barato e me diga a diferença de preço.',
];

/** Assistente do painel (D-125): pede mudanças em linguagem natural; ele mexe nos rascunhos. */
export default function AssistantIndex({ threads, selected, models, defaultModelId }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}/assistente`;
    const [state, setState] = useState<ThreadState | null>(selected);
    const [draft, setDraft] = useState('');
    const [modelId, setModelId] = useState(selected?.modelId ?? defaultModelId ?? '');
    const [sending, setSending] = useState(false);
    const [stopping, setStopping] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const endRef = useRef<HTMLDivElement>(null);
    const working = sending || state?.status === 'trabalhando';

    useEffect(() => {
        setState(selected);
        setModelId(selected?.modelId ?? defaultModelId ?? '');
    }, [selected, defaultModelId]);
    useEffect(() => {
        endRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [state?.messages.length, working]);

    // Enquanto o assistente trabalha, consulta o estado a cada 1,5 s.
    useEffect(() => {
        if (state?.status !== 'trabalhando') return;
        const timer = window.setInterval(async () => {
            const { ok, data } = await sendJson<ThreadState>('GET', `${base}/${state.id}/estado`);
            if (ok) setState(data);
        }, 1500);
        return () => window.clearInterval(timer);
    }, [state?.status, state?.id, base]);

    const send = async (text = draft.trim()) => {
        if (!text || working) return;
        setSending(true);
        setError(null);
        setDraft('');
        const { ok, data } = await postJson<ThreadState & { message?: string; errors?: Record<string, string[]> }>(base, {
            thread_id: state?.id ?? null,
            text,
            model_id: modelId || null,
        });
        setSending(false);
        if (!ok) {
            setError(Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'Não foi possível enviar.');
            setDraft(text);
            return;
        }
        setState(data);
        if (!state) window.history.replaceState({}, '', `${base}/${data.id}`);
    };

    const stop = async () => {
        if (!state || stopping) return;
        setStopping(true);
        setError(null);
        const { ok, data } = await postJson<ThreadState>(`${base}/${state.id}/parar`, {});
        setStopping(false);
        if (ok) setState(data);
        else setError('Não foi possível parar. Tente de novo.');
    };

    const decide = async (message: Message, decision: 'confirmar' | 'descartar') => {
        const { ok, data } = await postJson<ThreadState>(`${base}/acoes/${message.id}/${decision}`, {});
        if (ok) setState(data);
    };

    const remove = async (id: string) => {
        if (!window.confirm('Apagar esta conversa?')) return;
        await sendJson('DELETE', `${base}/${id}`);
        router.visit(base);
    };

    const all = state?.messages ?? [];
    const visible = all.filter((m) => m.role !== 'tool');
    // Resultado de cada chamada: a primeira mensagem de ferramenta com o mesmo id depois da chamada.
    const resultOf = (m: Message, callId: string) => all.slice(all.indexOf(m) + 1).find((r) => r.role === 'tool' && r.toolCallId === callId) ?? null;

    return (
        <AppLayout title="Assistente">
            <div className="flex h-full min-h-0">
                <aside className="flex w-72 shrink-0 flex-col border-r border-line">
                    <div className="p-3">
                        <Button className="w-full" variant="secondary" onClick={() => router.visit(base)}>
                            <Plus className="size-4" /> Nova conversa
                        </Button>
                    </div>
                    <ul className="scroll-thin flex-1 space-y-0.5 overflow-y-auto px-2 pb-3">
                        {threads.map((t) => (
                            <li key={t.id} className="group flex items-center">
                                <button
                                    type="button"
                                    onClick={() => router.visit(`${base}/${t.id}`)}
                                    className={cn(
                                        'min-w-0 flex-1 rounded-xl px-3 py-2 text-left text-sm transition',
                                        state?.id === t.id ? 'bg-surface-3 font-medium' : 'hover:bg-surface-2',
                                    )}
                                >
                                    <span className="block truncate">{t.title}</span>
                                    <span className="text-[11px] text-faint">{dateTime(t.updatedAt)}</span>
                                </button>
                                <IconButton label="Apagar" onClick={() => void remove(t.id)} className="border-0 opacity-0 group-hover:opacity-100">
                                    <Trash2 className="size-3.5" />
                                </IconButton>
                            </li>
                        ))}
                    </ul>
                </aside>

                <section className="flex min-w-0 flex-1 flex-col">
                    <header className="flex items-center gap-3 border-b border-line px-6 py-3">
                        <Sparkles className="size-4 text-accent" />
                        <h1 className="flex-1 truncate text-sm font-semibold">{state?.title ?? 'Assistente do painel'}</h1>
                        {state ? <span className="text-xs text-faint">{usd(state.costMicros)}</span> : null}
                        <Select className="h-8 w-56 text-[13px]" value={modelId} onChange={(e) => setModelId(e.target.value)} disabled={working}>
                            {models.length === 0 ? <option value="">Nenhum modelo com ferramentas</option> : null}
                            {models.map((m) => (
                                <option key={m.id} value={m.id}>
                                    {m.label} · {m.plan ? 'plano do Claude' : m.connection}
                                </option>
                            ))}
                        </Select>
                    </header>

                    <div className="scroll-thin flex-1 space-y-4 overflow-y-auto px-6 py-6">
                        {!state ? (
                            <div className="mx-auto flex max-w-xl flex-col items-center pt-10 text-center">
                                <Sparkles className="size-9 text-accent" />
                                <h2 className="mt-3 text-lg font-semibold">O que você quer mudar?</h2>
                                <p className="mt-1 text-sm text-muted">
                                    Peça em português: montar ou mudar fluxos, reescrever prompts, trocar modelos, criar agentes. O assistente mexe só nos rascunhos; publicar e
                                    ativar esperam o seu clique em Confirmar.
                                </p>
                                <div className="mt-6 w-full space-y-2">
                                    {EXAMPLES.map((e) => (
                                        <button
                                            key={e}
                                            type="button"
                                            onClick={() => setDraft(e)}
                                            className="w-full rounded-2xl border border-line px-4 py-3 text-left text-sm hover:bg-surface-2"
                                        >
                                            {e}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        ) : null}
                        {visible.map((m) => (
                            <MessageView key={m.id} message={m} resultOf={resultOf} onDecide={decide} />
                        ))}
                        {working ? (
                            <div className="flex items-center gap-2 text-sm text-muted">
                                <Loader2 className="size-4 animate-spin" /> Trabalhando…
                            </div>
                        ) : null}
                        {state?.status === 'falhou' ? (
                            <div className="flex items-start gap-2 rounded-2xl bg-danger/10 px-4 py-3 text-sm text-danger">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" /> {state.error}
                            </div>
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
                        {error ? <p className="mb-2 px-2 text-xs text-danger">{error}</p> : null}
                        <div className="flex items-end gap-2 rounded-[28px] border border-line bg-surface p-1.5 pl-4 shadow-soft">
                            <textarea
                                rows={2}
                                value={draft}
                                onChange={(e) => setDraft(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && !e.shiftKey) {
                                        e.preventDefault();
                                        void send();
                                    }
                                }}
                                placeholder={working ? 'Trabalhando… clique em parar para interromper' : 'Peça uma mudança no sistema'}
                                className="max-h-48 min-h-9 flex-1 resize-none bg-transparent py-2 text-sm outline-none placeholder:text-faint"
                            />
                            {state?.status === 'trabalhando' ? (
                                <button
                                    key="parar"
                                    type="button"
                                    onClick={() => void stop()}
                                    disabled={stopping}
                                    aria-label="Parar execução"
                                    title="Parar execução"
                                    className="flex size-9 items-center justify-center rounded-full bg-bubble-me text-bubble-me-fg transition disabled:opacity-60"
                                >
                                    {stopping ? <Loader2 className="size-4 animate-spin" /> : <Square className="size-3.5 fill-current" />}
                                </button>
                            ) : (
                                <button
                                    key="enviar"
                                    type="submit"
                                    disabled={!draft.trim() || working || !modelId}
                                    aria-label="Enviar"
                                    className="flex size-9 items-center justify-center rounded-full bg-bubble-me text-bubble-me-fg transition disabled:opacity-30"
                                >
                                    <ArrowUp className="size-4" />
                                </button>
                            )}
                        </div>
                    </form>
                </section>
            </div>
        </AppLayout>
    );
}

function MessageView({
    message: m,
    resultOf,
    onDecide,
}: {
    message: Message;
    resultOf: (m: Message, callId: string) => Message | null;
    onDecide: (m: Message, d: 'confirmar' | 'descartar') => void;
}) {
    if (m.role === 'user') {
        return (
            <div className="flex justify-end">
                <div className="max-w-[75%] rounded-3xl bg-bubble-me px-4 py-2.5 text-sm whitespace-pre-wrap text-bubble-me-fg">{m.text}</div>
            </div>
        );
    }
    if (m.role === 'evento' && m.action) {
        return <ActionCard message={m} onDecide={onDecide} />;
    }
    return (
        <div className="max-w-[85%] space-y-2">
            {m.text ? <div className="rounded-3xl bg-bubble px-4 py-2.5 text-sm leading-relaxed whitespace-pre-wrap">{m.text}</div> : null}
            {m.toolCalls?.map((c) => (
                <ToolStep key={c.id} call={c} result={resultOf(m, c.id)} />
            ))}
        </div>
    );
}

function ToolStep({ call, result }: { call: { name: string; arguments: Record<string, unknown> }; result: Message | null }) {
    const [open, setOpen] = useState(false);
    const target = String(call.arguments.agente ?? call.arguments.nome ?? call.arguments.consulta ?? call.arguments.alvo ?? '');
    return (
        <div className="rounded-2xl border border-dashed border-line px-3 py-2 text-xs">
            <button type="button" onClick={() => setOpen(!open)} className="flex w-full items-center gap-2 text-left text-muted">
                <Wrench className="size-3.5" />
                <span className="flex-1">
                    {TOOL_LABEL[call.name] ?? call.name}
                    {target ? <span className="text-faint"> · {target.slice(0, 60)}</span> : null}
                </span>
                {result?.isError ? <Badge tone="danger">erro</Badge> : null}
                <ChevronDown className={cn('size-3.5 transition', open && 'rotate-180')} />
            </button>
            {open ? (
                <pre className="scroll-thin mt-2 max-h-72 overflow-auto rounded-xl bg-surface-2 p-2 font-mono text-[11px] whitespace-pre-wrap">
                    {JSON.stringify(call.arguments, null, 2).slice(0, 3000)}
                    {result ? `\n\n→ ${result.text}` : ''}
                </pre>
            ) : null}
        </div>
    );
}

function ActionCard({ message, onDecide }: { message: Message; onDecide: (m: Message, d: 'confirmar' | 'descartar') => void }) {
    const action = message.action!;
    const [busy, setBusy] = useState(false);
    const tone = { pendente: 'warning', feita: 'success', descartada: 'neutral', falhou: 'danger' } as const;
    return (
        <div className="max-w-[85%] rounded-3xl border border-accent/40 bg-accent/5 px-5 py-4">
            <div className="flex items-center gap-2">
                <span className="text-sm font-semibold">{action.rotulo}</span>
                <Badge tone={tone[action.status]}>{action.status}</Badge>
            </div>
            {action.resumo ? <p className="mt-1 text-sm text-muted">{action.resumo}</p> : null}
            {action.resultado ? <p className="mt-2 text-sm">{action.resultado}</p> : null}
            {action.status === 'pendente' ? (
                <div className="mt-3 flex gap-2">
                    <Button
                        size="sm"
                        disabled={busy}
                        onClick={async () => {
                            setBusy(true);
                            await onDecide(message, 'confirmar');
                            setBusy(false);
                        }}
                    >
                        <Check className="size-4" /> Confirmar
                    </Button>
                    <Button size="sm" variant="secondary" disabled={busy} onClick={() => onDecide(message, 'descartar')}>
                        <X className="size-4" /> Descartar
                    </Button>
                </div>
            ) : null}
        </div>
    );
}
