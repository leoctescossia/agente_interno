import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Eye, EyeOff, FileWarning, FlaskConical, Paperclip, PencilLine } from 'lucide-react';
import { Fragment, useState } from 'react';
import { type ConversationCost, ConversationCostTotal, costParts, MessageCost } from '@/components/CostNote';
import { Dialog } from '@/components/Dialog';
import { Empty, Json, StatusBadge, Table, Td } from '@/components/data';
import { Badge, Button, Field, IconButton, Input, Segmented, Select, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, ms, tokens, usd } from '@/lib/format';

interface Attachment {
    id: string;
    kind: string;
    mime: string | null;
    status: string;
    problem: string | null;
    previewUrl: string | null;
}

interface TimelineItem {
    id: string;
    direction: 'in' | 'out';
    role: string;
    text: string;
    image?: string | null;
    seq: number | null;
    status: string | null;
    shadow: boolean;
    at: string;
    attachments: Attachment[];
}

interface StateRow {
    campo: string;
    label: string;
    valor: string;
    pii: boolean;
    fonte: string | null;
    confianca: number | null;
    confirmadoEm: string | null;
}

interface Turn {
    id: string;
    status: string;
    dryRun: boolean;
    dryRunOf: string | null;
    finished: boolean;
    range: string;
    etapa: string | null;
    agent: string | null;
    executionId: string | null;
    messages: string[];
    costMicros: number | null;
    latencyMs: number | null;
    error: string | null;
    workflowVersionId: string | null;
    createdAt: string;
}

interface Props {
    conversation: {
        id: string;
        key: string;
        status: string;
        etapa: string | null;
        agent: string | null;
        lastInboundAt: string | null;
        lastOutboundAt: string | null;
        apiClient: string | null;
        shadow: boolean;
        createdAt: string;
    };
    revealed: boolean;
    timeline: TimelineItem[];
    costs: ConversationCost;
    state: {
        version: number;
        rows: StateRow[];
        core: Record<string, unknown>;
        notes: { agente?: string; texto?: string }[];
        fields: { key: string; label: string; type: string }[];
        stages: { key: string; label: string; color: string }[];
    };
    turns: Turn[];
    executions: { id: string; status: string; dryRun: boolean; agent: string | null; etapa: string | null; steps: number; costMicros: number; startedAt: string }[];
    media: {
        id: string;
        page: number;
        status: string;
        classification: string | null;
        subtype: string;
        confidence: number | null;
        problems: string[];
        costMicros: number;
        appliedAt: string | null;
        fields: unknown;
        validations: unknown;
        quality: unknown;
        createdAt: string;
    }[];
    llmCalls: { id: string; slot: string; purpose: string; model: string; inputTokens: number; cachedTokens: number; outputTokens: number; costMicros: number | null; latencyMs: number; status: string; error: string | null; createdAt: string | null }[];
    toolCalls: { id: string; tool: string; status: string; cacheHit: boolean; latencyMs: number; error: string | null; input: unknown; output: unknown; createdAt: string | null }[];
    deliveries: { id: string; seq: number; event: string; status: string; attempts: number; httpStatus: number | null; error: string | null; createdAt: string }[];
    stateEvents: { id: string; path: string; before: string | null; after: string | null; accepted: boolean; origin: string; reason: string; actor: string | null; createdAt: string | null }[];
    versions: { id: string; label: string }[];
    can: { reveal: boolean; operate: boolean };
}

type Tab = 'conversa' | 'estado' | 'turnos' | 'midia' | 'modelo' | 'entregas' | 'alteracoes';

export default function ConversationShow(props: Props) {
    const { conversation, revealed, can } = props;
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}`;
    const url = `${base}/conversas/${conversation.id}`;
    const [tab, setTab] = useState<Tab>('conversa');
    const [dialog, setDialog] = useState<'reveal' | 'edit' | null>(null);

    return (
        <AppLayout
            title={conversation.key}
            header={
                <>
                    <IconButton label="Voltar para as conversas" onClick={() => router.visit(`${base}/conversas`)}>
                        <ArrowLeft className="size-4" />
                    </IconButton>
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2 text-base font-semibold">
                            {conversation.key} <StatusBadge kind="conversation" value={conversation.status} />
                        </div>
                        <div className="truncate text-xs text-muted">
                            Etapa {conversation.etapa ?? '—'} · responsável {conversation.agent ? `@${conversation.agent}` : '—'} · <ConversationCostTotal cost={props.costs} /> · {conversation.apiClient ?? 'sem cliente de API'}
                            {conversation.shadow ? ' · modo sombra' : ''}
                        </div>
                    </div>
                    {can.reveal ? (
                        revealed ? (
                            <Button variant="secondary" size="sm" onClick={() => router.post(`${url}/revelar`, { ocultar: true }, { preserveScroll: true })}>
                                <EyeOff className="size-4" /> Ocultar dados pessoais
                            </Button>
                        ) : (
                            <Button variant="secondary" size="sm" onClick={() => setDialog('reveal')}>
                                <Eye className="size-4" /> Revelar dados pessoais
                            </Button>
                        )
                    ) : null}
                    {can.operate ? (
                        <Button size="sm" onClick={() => setDialog('edit')}>
                            <PencilLine className="size-4" /> Editar estado
                        </Button>
                    ) : null}
                </>
            }
        >
            <div className="border-b border-line px-6 py-3">
                <Segmented
                    value={tab}
                    onChange={setTab}
                    options={[
                        { value: 'conversa', label: 'Conversa' },
                        { value: 'estado', label: 'Estado' },
                        { value: 'turnos', label: `Turnos (${props.turns.length})` },
                        { value: 'midia', label: `Mídia (${props.media.length})` },
                        { value: 'modelo', label: 'Modelo e ferramentas' },
                        { value: 'entregas', label: `Entregas (${props.deliveries.length})` },
                        { value: 'alteracoes', label: 'Alterações do estado' },
                    ]}
                />
            </div>
            {revealed ? <div className="mx-6 mt-4 rounded-2xl bg-warning/10 px-4 py-2 text-xs text-warning">Dados pessoais revelados por tempo limitado. O acesso foi registrado na auditoria.</div> : null}

            <div className="p-6">
                {tab === 'conversa' ? <Timeline items={props.timeline} costs={props.costs} /> : null}
                {tab === 'estado' ? <StatePanel state={props.state} /> : null}
                {tab === 'turnos' ? <Turns {...props} url={url} base={base} /> : null}
                {tab === 'midia' ? <Media media={props.media} revealed={revealed} /> : null}
                {tab === 'modelo' ? <ModelCalls llm={props.llmCalls} tools={props.toolCalls} /> : null}
                {tab === 'entregas' ? <Deliveries deliveries={props.deliveries} base={base} /> : null}
                {tab === 'alteracoes' ? <StateEvents events={props.stateEvents} /> : null}
            </div>

            <RevealDialog open={dialog === 'reveal'} onClose={() => setDialog(null)} url={url} />
            <EditStateDialog open={dialog === 'edit'} onClose={() => setDialog(null)} url={url} state={props.state} />
        </AppLayout>
    );
}

function Timeline({ items, costs }: { items: TimelineItem[]; costs: ConversationCost }) {
    if (items.length === 0) return <Empty>Sem mensagens.</Empty>;
    return (
        <div className="mx-auto max-w-3xl space-y-3">
            <p className="text-center text-xs text-muted">
                <ConversationCostTotal cost={costs} />
                {costParts(costs) ? ` (${costParts(costs)})` : ''}
            </p>
            {items.map((m) => (
                <div key={m.id} className={cn('flex', m.direction === 'in' ? 'justify-start' : 'justify-end')}>
                    <div className="max-w-[78%] space-y-1">
                        <div
                            className={cn(
                                'rounded-3xl px-4 py-2.5 text-sm whitespace-pre-wrap',
                                m.direction === 'in' ? 'rounded-bl-lg bg-bubble' : 'rounded-br-lg bg-bubble-me text-bubble-me-fg',
                                m.shadow && 'opacity-60',
                            )}
                        >
                            {m.image ? (
                                <a href={m.image} target="_blank" rel="noreferrer">
                                    <img src={m.image} alt="Imagem enviada pelo fluxo" className="max-h-72 rounded-2xl" />
                                </a>
                            ) : null}
                            {m.text || (m.attachments.length || m.image ? null : '—')}
                            {m.attachments.map((a) => (
                                <div key={a.id} className="mt-1 flex items-center gap-2 text-xs">
                                    <Paperclip className="size-3.5" />
                                    {a.previewUrl ? (
                                        <a href={a.previewUrl} target="_blank" rel="noreferrer" className="underline">
                                            {a.kind} ({a.mime ?? '?'})
                                        </a>
                                    ) : (
                                        <span>
                                            {a.kind} ({a.status})
                                        </span>
                                    )}
                                    {a.problem ? <span className="text-warning">· {a.problem}</span> : null}
                                </div>
                            ))}
                        </div>
                        <div className={cn('px-2 text-[11px] text-faint', m.direction === 'out' && 'text-right')}>
                            {m.seq !== null ? `#${m.seq} · ` : ''}
                            {dateTime(m.at)}
                            {m.status ? ` · ${m.status}` : ''}
                            {m.shadow ? ' · sombra' : ''}
                        </div>
                        {costs.byMessage[m.id] ? (
                            <div className="text-right">
                                <MessageCost cost={costs.byMessage[m.id]} />
                            </div>
                        ) : null}
                    </div>
                </div>
            ))}
        </div>
    );
}

function StatePanel({ state }: { state: Props['state'] }) {
    return (
        <div className="grid gap-6 xl:grid-cols-[1fr_380px]">
            <div className="rounded-3xl border border-line">
                <div className="border-b border-line px-4 py-3 text-sm font-semibold">Dados do cliente · versão {state.version}</div>
                <Table head={['Campo', 'Valor', 'Fonte', 'Confiança']}>
                    {state.rows.map((r) => (
                        <tr key={r.campo}>
                            <Td>
                                <div className="font-medium">{r.label}</div>
                                <div className="text-[11px] text-faint">{r.campo}</div>
                            </Td>
                            <Td className="font-mono text-xs">
                                {r.valor}
                                {r.pii ? <Badge className="ml-2">pessoal</Badge> : null}
                            </Td>
                            <Td className="text-muted">{r.fonte ?? '—'}</Td>
                            <Td className="text-muted">{r.confianca !== null ? r.confianca.toFixed(2) : '—'}</Td>
                        </tr>
                    ))}
                    {state.rows.length === 0 ? (
                        <tr>
                            <Td colSpan={4} className="py-8 text-center text-muted">
                                Nenhum dado registrado.
                            </Td>
                        </tr>
                    ) : null}
                </Table>
            </div>
            <div className="space-y-4">
                <div className="rounded-3xl border border-line p-4">
                    <div className="mb-2 text-sm font-semibold">Notas entre agentes</div>
                    {state.notes.length === 0 ? <p className="text-xs text-muted">Nenhuma nota.</p> : null}
                    <ul className="space-y-2 text-sm">
                        {state.notes.map((n, i) => (
                            <li key={i}>
                                <span className="font-medium">@{n.agente ?? '?'}</span> <span className="text-muted">{n.texto}</span>
                            </li>
                        ))}
                    </ul>
                </div>
                <div>
                    <div className="mb-2 text-[11px] font-semibold tracking-wide text-faint uppercase">Núcleo do estado</div>
                    <Json value={state.core} />
                </div>
            </div>
        </div>
    );
}

function Turns({ turns, versions, can, url, base }: Props & { url: string; base: string }) {
    const [open, setOpen] = useState<string | null>(null);
    const [dry, setDry] = useState<Turn | null>(null);
    const [version, setVersion] = useState('');
    if (turns.length === 0) return <Empty>Nenhum turno.</Empty>;
    return (
        <>
            <Table head={['Quando', 'Status', 'Mensagens', 'Etapa', 'Agente', 'Custo', 'Latência', '']}>
                {turns.map((t) => (
                    <Fragment key={t.id}>
                        <tr className="cursor-pointer hover:bg-surface-2/60" onClick={() => setOpen(open === t.id ? null : t.id)}>
                            <Td className="whitespace-nowrap">{dateTime(t.createdAt)}</Td>
                            <Td>
                                {t.dryRun ? <Badge tone="accent">{t.finished ? 'dry-run' : 'dry-run em execução'}</Badge> : <StatusBadge kind="turn" value={t.status} />}
                                {t.error ? <FileWarning className="ml-2 inline size-4 text-danger" /> : null}
                            </Td>
                            <Td className="text-muted">{t.range}</Td>
                            <Td className="text-muted">{t.etapa ?? '—'}</Td>
                            <Td className="text-muted">{t.agent ? `@${t.agent}` : '—'}</Td>
                            <Td className="text-muted">{usd(t.costMicros)}</Td>
                            <Td className="text-muted">{t.latencyMs !== null ? ms(t.latencyMs) : '—'}</Td>
                            <Td className="text-right whitespace-nowrap" onClick={(e) => e.stopPropagation()}>
                                {t.executionId ? (
                                    <Link href={`${base}/execucoes/${t.executionId}`} className="text-xs text-accent hover:underline">
                                        execução
                                    </Link>
                                ) : null}
                                {can.operate && !t.dryRun && t.status === 'committed' ? (
                                    <button
                                        type="button"
                                        className="ml-3 text-xs text-accent hover:underline"
                                        onClick={() => {
                                            setDry(t);
                                            setVersion(t.workflowVersionId ?? versions[0]?.id ?? '');
                                        }}
                                    >
                                        dry-run
                                    </button>
                                ) : null}
                            </Td>
                        </tr>
                        {open === t.id ? (
                            <tr>
                                <Td colSpan={8} className="bg-surface-2/40">
                                    {t.messages.length ? (
                                        <div className="mb-2 space-y-1">
                                            {t.messages.map((m, i) => (
                                                <div key={i} className="w-fit rounded-2xl bg-bubble px-3 py-1.5 text-sm">
                                                    {m}
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="mb-2 text-xs text-muted">Sem mensagens.</p>
                                    )}
                                    {t.error ? <p className="text-xs text-danger">{t.error}</p> : null}
                                    {t.dryRunOf ? <p className="text-xs text-muted">Reexecução em teste do turno {t.dryRunOf}.</p> : null}
                                </Td>
                            </tr>
                        ) : null}
                    </Fragment>
                ))}
            </Table>
            <Dialog
                open={dry !== null}
                onOpenChange={(o) => !o && setDry(null)}
                title="Reexecutar em teste"
                description="Reexecuta o turno com as mesmas mensagens contra o estado atual e a versão de fluxo escolhida. Nada é gravado no estado nem entregue; as chamadas aos modelos são reais e têm custo."
            >
                <Field label="Versão do fluxo">
                    <Select value={version} onChange={(e) => setVersion(e.target.value)}>
                        {versions.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <div className="mt-5 flex justify-end">
                    <Button
                        disabled={!version}
                        onClick={() => dry && router.post(`${url}/turnos/${dry.id}/dry-run`, { workflow_version_id: version }, { preserveScroll: true, onFinish: () => setDry(null) })}
                    >
                        <FlaskConical className="size-4" /> Reexecutar
                    </Button>
                </div>
            </Dialog>
        </>
    );
}

function Media({ media, revealed }: { media: Props['media']; revealed: boolean }) {
    const [open, setOpen] = useState<string | null>(null);
    if (media.length === 0) return <Empty>Nenhum arquivo analisado.</Empty>;
    return (
        <div className="space-y-3">
            {media.map((m) => (
                <div key={m.id} className="rounded-3xl border border-line">
                    <button type="button" className="flex w-full flex-wrap items-center gap-2 p-4 text-left text-sm" onClick={() => setOpen(open === m.id ? null : m.id)}>
                        <span className="font-medium">{m.classification ?? 'não classificado'}</span>
                        <span className="text-muted">{m.subtype}</span>
                        <Badge tone={m.status === 'analyzed' ? 'success' : 'warning'}>{m.status}</Badge>
                        {m.problems.map((p) => (
                            <Badge key={p} tone="warning">
                                {p}
                            </Badge>
                        ))}
                        <span className="ml-auto text-xs text-faint">
                            pág. {m.page} · {m.confidence !== null ? m.confidence.toFixed(2) : '—'} · {usd(m.costMicros)} · {m.appliedAt ? 'aplicada' : 'pendente'} · {dateTime(m.createdAt)}
                        </span>
                    </button>
                    {open === m.id ? (
                        <div className="grid gap-3 border-t border-line p-4 lg:grid-cols-3">
                            <div>
                                <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Campos {revealed ? '' : '(mascarados)'}</div>
                                <Json value={m.fields} />
                            </div>
                            <div>
                                <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Validações</div>
                                <Json value={m.validations} />
                            </div>
                            <div>
                                <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Qualidade</div>
                                <Json value={m.quality} />
                            </div>
                        </div>
                    ) : null}
                </div>
            ))}
        </div>
    );
}

function ModelCalls({ llm, tools }: { llm: Props['llmCalls']; tools: Props['toolCalls'] }) {
    const [open, setOpen] = useState<string | null>(null);
    return (
        <div className="space-y-6">
            <div className="rounded-3xl border border-line">
                <div className="border-b border-line px-4 py-3 text-sm font-semibold">Chamadas aos modelos</div>
                <Table head={['Quando', 'Finalidade', 'Modelo', 'Entrada', 'Cache', 'Saída', 'Custo', 'Latência', 'Status']}>
                    {llm.map((c) => (
                        <tr key={c.id}>
                            <Td className="whitespace-nowrap">{dateTime(c.createdAt)}</Td>
                            <Td>{c.purpose}</Td>
                            <Td className="text-muted">{c.model}</Td>
                            <Td className="text-muted">{tokens(c.inputTokens)}</Td>
                            <Td className="text-muted">{tokens(c.cachedTokens)}</Td>
                            <Td className="text-muted">{tokens(c.outputTokens)}</Td>
                            <Td className="text-muted">{c.costMicros === null ? 'sem preço' : usd(c.costMicros)}</Td>
                            <Td className="text-muted">{ms(c.latencyMs)}</Td>
                            <Td>
                                <Badge tone={c.status === 'ok' ? 'success' : 'danger'}>{c.status}</Badge>
                                {c.error ? <div className="mt-1 max-w-64 truncate text-xs text-danger" title={c.error}>{c.error}</div> : null}
                            </Td>
                        </tr>
                    ))}
                </Table>
                {llm.length === 0 ? <p className="p-4 text-sm text-muted">Nenhuma chamada.</p> : null}
            </div>
            <div className="rounded-3xl border border-line">
                <div className="border-b border-line px-4 py-3 text-sm font-semibold">Ferramentas</div>
                <Table head={['Quando', 'Ferramenta', 'Status', 'Cache', 'Latência', '']}>
                    {tools.map((t) => (
                        <Fragment key={t.id}>
                            <tr>
                                <Td className="whitespace-nowrap">{dateTime(t.createdAt)}</Td>
                                <Td>{t.tool}</Td>
                                <Td>
                                    <Badge tone={t.status === 'ok' ? 'success' : 'danger'}>{t.status}</Badge>
                                </Td>
                                <Td className="text-muted">{t.cacheHit ? 'sim' : 'não'}</Td>
                                <Td className="text-muted">{ms(t.latencyMs)}</Td>
                                <Td className="text-right">
                                    <button type="button" className="text-xs text-accent" onClick={() => setOpen(open === t.id ? null : t.id)}>
                                        entrada e saída
                                    </button>
                                </Td>
                            </tr>
                            {open === t.id ? (
                                <tr>
                                    <Td colSpan={6} className="grid gap-3 lg:grid-cols-2">
                                        <Json value={t.input} />
                                        <Json value={t.output ?? t.error} />
                                    </Td>
                                </tr>
                            ) : null}
                        </Fragment>
                    ))}
                </Table>
                {tools.length === 0 ? <p className="p-4 text-sm text-muted">Nenhuma ferramenta usada.</p> : null}
            </div>
        </div>
    );
}

function Deliveries({ deliveries, base }: { deliveries: Props['deliveries']; base: string }) {
    if (deliveries.length === 0) return <Empty>Nenhuma entrega.</Empty>;
    return (
        <Table head={['Criada', 'Seq', 'Evento', 'Status', 'Tentativas', 'HTTP', '']}>
            {deliveries.map((d) => (
                <tr key={d.id}>
                    <Td className="whitespace-nowrap">{dateTime(d.createdAt)}</Td>
                    <Td className="text-muted">{d.seq}</Td>
                    <Td className="text-muted">{d.event}</Td>
                    <Td>
                        <StatusBadge kind="delivery" value={d.status} />
                    </Td>
                    <Td className="text-muted">{d.attempts}</Td>
                    <Td className="text-muted">{d.httpStatus ?? '—'}</Td>
                    <Td className="text-right">
                        <Link href={`${base}/entregas?ver=${d.id}`} className="text-xs text-accent hover:underline">
                            detalhes
                        </Link>
                    </Td>
                </tr>
            ))}
        </Table>
    );
}

function StateEvents({ events }: { events: Props['stateEvents'] }) {
    if (events.length === 0) return <Empty>Nenhuma alteração registrada.</Empty>;
    return (
        <Table head={['Quando', 'Campo', 'Antes', 'Depois', 'Aceita', 'Origem', 'Motivo', 'Quem']}>
            {events.map((e) => (
                <tr key={e.id}>
                    <Td className="whitespace-nowrap">{dateTime(e.createdAt)}</Td>
                    <Td className="font-mono text-xs">{e.path}</Td>
                    <Td className="max-w-48 truncate font-mono text-xs text-muted" title={e.before ?? ''}>
                        {e.before ?? '—'}
                    </Td>
                    <Td className="max-w-48 truncate font-mono text-xs" title={e.after ?? ''}>
                        {e.after ?? '—'}
                    </Td>
                    <Td>{e.accepted ? <Badge tone="success">sim</Badge> : <Badge tone="warning">não</Badge>}</Td>
                    <Td className="text-muted">{e.origin}</Td>
                    <Td className="text-muted">{e.reason}</Td>
                    <Td className="text-muted">{e.actor ?? '—'}</Td>
                </tr>
            ))}
        </Table>
    );
}

function RevealDialog({ open, onClose, url }: { open: boolean; onClose: () => void; url: string }) {
    const form = useForm({ reason: '' });
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()} title="Revelar dados pessoais" description="Os dados desta conversa ficam visíveis por 15 minutos para você. O motivo e o acesso ficam na auditoria.">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(`${url}/revelar`, { preserveScroll: true, onSuccess: () => { form.reset(); onClose(); } });
                }}
            >
                <Field label="Motivo" error={form.errors.reason}>
                    <Textarea rows={3} autoFocus value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                </Field>
                <div className="mt-5 flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Revelar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

function EditStateDialog({ open, onClose, url, state }: { open: boolean; onClose: () => void; url: string; state: Props['state'] }) {
    const form = useForm({ action: 'campo', campo: state.fields[0]?.key ?? '', valor: '', fonte: 'confirmado', etapa: state.stages[0]?.key ?? '', reason: '' });
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()} title="Editar estado" description="Alterações passam pela mesma validação dos agentes e ficam registradas no histórico do estado e na auditoria.">
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(`${url}/estado`, { preserveScroll: true, onSuccess: () => { form.reset('valor', 'reason'); onClose(); } });
                }}
            >
                <Segmented
                    value={form.data.action}
                    onChange={(v) => form.setData('action', v)}
                    options={[
                        { value: 'campo', label: 'Alterar campo' },
                        { value: 'apagar', label: 'Apagar campo' },
                        { value: 'etapa', label: 'Mudar etapa' },
                    ]}
                />
                {form.data.action !== 'etapa' ? (
                    <Field label="Campo" error={form.errors.campo}>
                        <Select value={form.data.campo} onChange={(e) => form.setData('campo', e.target.value)}>
                            {(form.data.action === 'apagar' ? state.rows.map((r) => ({ key: r.campo, label: r.label })) : state.fields).map((f) => (
                                <option key={f.key} value={f.key}>
                                    {f.label} ({f.key})
                                </option>
                            ))}
                        </Select>
                    </Field>
                ) : (
                    <Field label="Etapa" error={form.errors.etapa}>
                        <Select value={form.data.etapa} onChange={(e) => form.setData('etapa', e.target.value)}>
                            {state.stages.map((s) => (
                                <option key={s.key} value={s.key}>
                                    {s.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                )}
                {form.data.action === 'campo' ? (
                    <>
                        <Field label="Valor" error={form.errors.valor}>
                            <Input value={form.data.valor} onChange={(e) => form.setData('valor', e.target.value)} />
                        </Field>
                        <Field label="Fonte">
                            <Select value={form.data.fonte} onChange={(e) => form.setData('fonte', e.target.value)}>
                                <option value="confirmado">confirmado pelo cliente</option>
                                <option value="externo">externo (sistema ou atendente)</option>
                            </Select>
                        </Field>
                    </>
                ) : null}
                <Field label="Motivo" error={form.errors.reason}>
                    <Textarea rows={2} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                </Field>
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Salvar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}
