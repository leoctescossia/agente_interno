import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowUp, Loader2, Paperclip, Plus, Activity, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { type ConversationCost, ConversationCostTotal, MessageCost } from '@/components/CostNote';
import { Badge, Button, IconButton } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { attachmentProblem } from '@/lib/upload';
import { cn } from '@/lib/cn';
import { dateTime } from '@/lib/format';
import { useExecutionChannel } from '@/lib/live';

interface Props {
    conversationKey: string;
    conversationId: string | null;
    messages: { id: string; direction: 'in' | 'out'; text: string; image?: string | null; status: string | null; at: string; attachments: { id: string; kind: string; status: string; problem: string | null }[] }[];
    etapa: string | null;
    costs: ConversationCost | null;
    agent: string | null;
    waiting: boolean;
    lastError: string | null;
    executionId: string | null;
    executionStatus: string | null;
    tenantId: string;
    maxUploadKb: number;
}

export default function SimulatorIndex(props: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}`;
    const form = useForm<{ text: string; file: File | null }>({ text: '', file: null });
    const fileInput = useRef<HTMLInputElement>(null);
    const bottom = useRef<HTMLDivElement>(null);
    const waiting = props.waiting || props.executionStatus === 'running';

    // Atualiza ao vivo quando uma execução desta conversa muda; sem Reverb, consulta a cada 2 s enquanto espera.
    useExecutionChannel(`tenant.${props.tenantId}.executions`, () => router.reload({ only: ['messages', 'costs', 'etapa', 'agent', 'waiting', 'lastError', 'executionId', 'executionStatus'] }));
    useEffect(() => {
        if (!waiting) return;
        const timer = window.setInterval(() => router.reload({ only: ['messages', 'costs', 'etapa', 'agent', 'waiting', 'lastError', 'executionId', 'executionStatus'] }), 2000);
        return () => window.clearInterval(timer);
    }, [waiting]);
    useEffect(() => {
        bottom.current?.scrollIntoView({ block: 'end' });
    }, [props.messages.length, waiting]);

    const send = (e: React.FormEvent) => {
        e.preventDefault();
        const problem = attachmentProblem(form.data.file);
        if (problem) {
            form.setError('file', problem);
            return;
        }
        form.clearErrors();
        form.post(`${base}/simulador`, { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <AppLayout
            title="Simulador"
            header={
                <>
                    <div className="min-w-0 flex-1">
                        <h1 className="text-base font-semibold">Simulador</h1>
                        <p className="truncate text-xs text-muted">
                            Conversa de teste pelo mesmo caminho da API, com o fluxo ativo. Chave: <span className="font-mono">{props.conversationKey}</span>
                        </p>
                    </div>
                    {props.etapa ? <Badge tone="accent">etapa {props.etapa}</Badge> : null}
                    {props.agent ? <Badge>@{props.agent}</Badge> : null}
                    <span className="text-xs text-muted">
                        <ConversationCostTotal cost={props.costs} />
                    </span>
                    {props.executionId ? (
                        <Link href={`${base}/execucoes/${props.executionId}`} className="inline-flex items-center gap-1 text-xs text-accent hover:underline">
                            <Activity className="size-3.5" /> ver execução
                        </Link>
                    ) : null}
                    {props.conversationId ? (
                        <Link href={`${base}/conversas/${props.conversationId}`} className="text-xs text-accent hover:underline">
                            ver conversa
                        </Link>
                    ) : null}
                    <Button variant="secondary" size="sm" onClick={() => router.post(`${base}/simulador/nova`)}>
                        <Plus className="size-4" /> Nova conversa
                    </Button>
                </>
            }
        >
            <div className="flex h-full flex-col">
                <div className="scroll-thin flex-1 space-y-3 overflow-y-auto px-6 py-6">
                    <div className="mx-auto max-w-2xl space-y-3">
                        {props.messages.length === 0 ? <p className="py-16 text-center text-sm text-muted">Escreva como se fosse o cliente. As respostas vêm dos agentes do fluxo ativo.</p> : null}
                        {props.messages.map((m) => (
                            <div key={m.id} className={cn('flex', m.direction === 'in' ? 'justify-end' : 'justify-start')}>
                                <div className="max-w-[80%]">
                                    <div className={cn('rounded-3xl px-4 py-2.5 text-sm whitespace-pre-wrap', m.direction === 'in' ? 'rounded-br-lg bg-bubble-me text-bubble-me-fg' : 'rounded-bl-lg bg-bubble')}>
                                        {m.image ? <img src={m.image} alt="Imagem enviada pelo fluxo" className="max-h-72 rounded-2xl" /> : null}
                                        {m.text}
                                        {m.attachments.map((a) => (
                                            <div key={a.id} className="mt-1 flex items-center gap-1 text-xs opacity-80">
                                                <Paperclip className="size-3" /> {a.kind} · {a.status}
                                                {a.problem ? ` · ${a.problem}` : ''}
                                            </div>
                                        ))}
                                    </div>
                                    <div className={cn('px-2 pt-0.5 text-[11px] text-faint', m.direction === 'in' && 'text-right')}>{dateTime(m.at)}</div>
                                    <MessageCost cost={props.costs?.byMessage[m.id]} />
                                </div>
                            </div>
                        ))}
                        {waiting ? (
                            <div className="flex items-center gap-2 text-xs text-muted">
                                <Loader2 className="size-3.5 animate-spin" /> Os agentes estão respondendo… (precisa do Horizon rodando)
                            </div>
                        ) : null}
                        {!waiting && props.lastError ? <p className="text-xs text-danger">Último turno falhou: {props.lastError}</p> : null}
                        <div ref={bottom} />
                    </div>
                </div>
                <form onSubmit={send} className="border-t border-line p-4">
                    <div className="mx-auto flex max-w-2xl items-end gap-2 rounded-3xl border border-line bg-surface-2 p-2">
                        <input ref={fileInput} type="file" hidden onChange={(e) => form.setData('file', e.target.files?.[0] ?? null)} />
                        <IconButton type="button" label="Anexar arquivo" onClick={() => fileInput.current?.click()}>
                            <Paperclip className="size-4" />
                        </IconButton>
                        <div className="min-w-0 flex-1">
                            {form.data.file ? (
                                <div className="mb-1 inline-flex items-center gap-1 rounded-full bg-surface px-2 py-0.5 text-xs">
                                    {form.data.file.name}
                                    <button type="button" aria-label="Remover anexo" onClick={() => form.setData('file', null)}>
                                        <X className="size-3" />
                                    </button>
                                </div>
                            ) : null}
                            <textarea
                                rows={1}
                                value={form.data.text}
                                onChange={(e) => form.setData('text', e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && !e.shiftKey) send(e);
                                }}
                                placeholder="Mensagem do cliente…"
                                className="max-h-40 w-full resize-none bg-transparent px-2 py-2 text-sm outline-none"
                            />
                        </div>
                        <IconButton type="submit" label="Enviar" disabled={form.processing} className="bg-bubble-me text-bubble-me-fg">
                            <ArrowUp className="size-4" />
                        </IconButton>
                    </div>
                    {form.errors.text || form.errors.file ? <p className="mx-auto mt-1 max-w-2xl text-xs text-danger">{form.errors.text ?? form.errors.file}</p> : null}
                </form>
            </div>
        </AppLayout>
    );
}
