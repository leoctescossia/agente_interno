import { Link, router, usePage } from '@inertiajs/react';
import { Background, BackgroundVariant, ReactFlow, ReactFlowProvider } from '@xyflow/react';
import {
    AlertTriangle,
    ArrowRightLeft,
    AtSign,
    Brain,
    ChevronDown,
    CircleCheck,
    CircleX,
    Clock,
    FlaskConical,
    Loader2,
    MessageSquareReply,
    Radio,
    RotateCcw,
    Tag,
    Wrench,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { toRfEdges, toRfNodes } from '@/components/flow/convert';
import { type NodeRunState, nodeTypes } from '@/components/flow/FlowNode';
import { type FileReading, FileReadings } from '@/components/FileReadings';
import { Badge, Button, IconButton, Segmented, Select } from '@/components/ui';
import { type Review, SupervisionReviewCard } from '@/components/SupervisionReview';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, ms, tokens, usd } from '@/lib/format';
import { type AgentRef, type GraphData, NODE_META, type NodeType } from '@/lib/graph';
import { type ExecutionEventMessage, useExecutionChannel } from '@/lib/live';

interface Summary {
    id: string;
    status: 'running' | 'ok' | 'sem_resposta' | 'falhou' | 'descartada';
    dryRun: boolean;
    workflow: string | null;
    conversationKey: string | null;
    etapa: string | null;
    agent: string | null;
    steps: number;
    transfers: number;
    costMicros: number;
    durationMs: number | null;
    error: string | null;
    preview: string | null;
    startedAt: string;
}

interface Step {
    id: string;
    seq: number;
    nodeId: string;
    nodeType: NodeType;
    kind: 'no' | 'consulta' | 'reescrita' | 'contingencia';
    agentId: string | null;
    status: string;
    input: Record<string, unknown> | null;
    output: Record<string, unknown> | null;
    reasoning: string | null;
    toolCalls: { ferramenta: string; entrada: unknown; saida: unknown }[] | null;
    inputTokens: number;
    outputTokens: number;
    costMicros: number;
    latencyMs: number;
    error: string | null;
    startedAt: string;
}

interface EventItem {
    seq: number | null;
    type: string;
    payload: Record<string, unknown>;
    at?: string;
}

interface Detail extends Omit<Summary, 'steps'> {
    stepCount: number;
    finishedAt: string | null;
    graph: GraphData | null;
    workflowId: string | null;
    workflowVersionId: string | null;
    currentVersionId: string | null;
    output: { mensagens?: string[]; acao?: string } | null;
    incoming: { id: string; text: string; at: string | null }[];
    files: FileReading[];
    steps: Step[];
    events: EventItem[];
    reviews: Review[];
}

interface Props {
    executions: Summary[];
    selected: Detail | null;
    filters: { status?: string; agente?: string; fluxo?: string; teste?: string };
    workflows: { id: string; name: string }[];
    agents: AgentRef[];
    tenantId: string;
    canRerun: boolean;
    unrun: { id: string; conversationId: string; conversationKey: string; error: string; text: string; at: string }[];
}

const STATUS: Record<Summary['status'], { label: string; tone: 'neutral' | 'success' | 'danger' | 'warning' | 'accent' }> = {
    running: { label: 'Em execução', tone: 'accent' },
    ok: { label: 'Respondeu', tone: 'success' },
    sem_resposta: { label: 'Sem resposta', tone: 'neutral' },
    falhou: { label: 'Falhou', tone: 'danger' },
    descartada: { label: 'Descartada', tone: 'warning' },
};

const KIND_LABEL: Record<Step['kind'], string> = { no: '', consulta: 'consultado', reescrita: 'reescrevendo', contingencia: 'contingência' };

export default function ExecutionsIndex(props: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/execucoes`;
    const { executions, selected, filters, workflows, agents } = props;

    // Lista ao vivo: novas execuções e mudanças de status chegam pelo canal do tenant.
    const reloadTimer = useRef<number | null>(null);
    useExecutionChannel(`tenant.${props.tenantId}.executions`, (e) => {
        if (e.type !== 'execution.started' && e.type !== 'execution.finished') return;
        if (reloadTimer.current) window.clearTimeout(reloadTimer.current);
        reloadTimer.current = window.setTimeout(() => router.reload({ only: e.execution_id === selected?.id ? ['executions', 'selected'] : ['executions'] }), 400);
    });

    const filter = (patch: Record<string, string | undefined>) => {
        const query = Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v !== undefined && v !== ''));
        router.get(selected ? `${base}/${selected.id}` : base, query, { preserveState: true, preserveScroll: true });
    };

    return (
        <AppLayout title={selected ? 'Execução' : 'Execuções'}>
            <div className="flex h-full min-h-0">
                <aside className="flex w-[360px] shrink-0 flex-col border-r border-line">
                    <div className="space-y-3 px-4 pt-4 pb-3">
                        <div className="flex items-center justify-between">
                            <h1 className="text-base font-semibold">Execuções</h1>
                            <span className="inline-flex items-center gap-1 text-[11px] text-muted">
                                <Radio className="size-3 text-success" /> ao vivo
                            </span>
                        </div>
                        <div className="flex gap-2">
                            <Select value={filters.status ?? ''} onChange={(e) => filter({ status: e.target.value || undefined })} className="h-8 text-xs">
                                <option value="">Todos os status</option>
                                {Object.entries(STATUS).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v.label}
                                    </option>
                                ))}
                            </Select>
                            <Select value={filters.agente ?? ''} onChange={(e) => filter({ agente: e.target.value || undefined })} className="h-8 text-xs">
                                <option value="">Todos os agentes</option>
                                {agents.map((a) => (
                                    <option key={a.id} value={a.key}>
                                        {a.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="flex gap-2">
                            <Select value={filters.fluxo ?? ''} onChange={(e) => filter({ fluxo: e.target.value || undefined })} className="h-8 text-xs">
                                <option value="">Todos os fluxos</option>
                                {workflows.map((w) => (
                                    <option key={w.id} value={w.id}>
                                        {w.name}
                                    </option>
                                ))}
                            </Select>
                            <Select value={filters.teste ?? ''} onChange={(e) => filter({ teste: e.target.value || undefined })} className="h-8 text-xs">
                                <option value="">Reais e testes</option>
                                <option value="0">Só reais</option>
                                <option value="1">Só testes</option>
                            </Select>
                        </div>
                    </div>
                    <ul className="scroll-thin flex-1 overflow-y-auto px-2 pb-3">
                        {props.unrun.length > 0 && !filters.status && !filters.agente && !filters.fluxo && filters.teste !== '1' ? <Unrun items={props.unrun} /> : null}
                        {executions.map((e) => (
                            <li key={e.id}>
                                <Link
                                    href={`${base}/${e.id}`}
                                    data={filters}
                                    preserveScroll
                                    className={cn('block rounded-2xl px-3 py-2.5 transition', selected?.id === e.id ? 'bg-surface-3' : 'hover:bg-surface-2')}
                                >
                                    <div className="flex items-center gap-2">
                                        <AgentDot agent={agents.find((a) => a.key === e.agent)} />
                                        <span className="min-w-0 flex-1 truncate text-sm font-medium">{e.conversationKey ?? 'Teste'}</span>
                                        <span className="text-[11px] text-faint">{dateTime(e.startedAt)}</span>
                                    </div>
                                    <div className="mt-1 line-clamp-1 pl-8 text-xs text-muted">{e.preview ?? e.error ?? '—'}</div>
                                    <div className="mt-1.5 flex flex-wrap items-center gap-1.5 pl-8">
                                        <Badge tone={STATUS[e.status].tone}>
                                            {e.status === 'running' ? <Loader2 className="size-3 animate-spin" /> : null}
                                            {STATUS[e.status].label}
                                        </Badge>
                                        {e.dryRun ? <Badge>teste</Badge> : null}
                                        {e.etapa ? <Badge tone="accent">{e.etapa}</Badge> : null}
                                        {e.transfers > 0 ? <span className="text-[11px] text-faint">{e.transfers} passagem(ns)</span> : null}
                                        <span className="ml-auto text-[11px] text-faint">{usd(e.costMicros)}</span>
                                    </div>
                                </Link>
                            </li>
                        ))}
                        {executions.length === 0 ? <li className="px-3 py-8 text-center text-sm text-muted">Nenhuma execução ainda.</li> : null}
                    </ul>
                </aside>

                {selected ? (
                    <ExecutionView key={selected.id} detail={selected} agents={agents} canRerun={props.canRerun} base={base} />
                ) : (
                    <div className="flex flex-1 items-center justify-center p-10 text-center text-sm text-muted">
                        Escolha uma execução para ver a conversa entre os agentes, o raciocínio e o caminho no fluxo.
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

/** Mensagens que falharam antes de rodar um fluxo (ex.: nenhum fluxo ativo): não viram execução. */
function Unrun({ items }: { items: Props['unrun'] }) {
    const { tenant } = usePage().props;
    const [open, setOpen] = useState(true);
    return (
        <li className="mb-2 rounded-2xl border border-danger/30 bg-danger/5 px-3 py-2.5">
            <button type="button" onClick={() => setOpen(!open)} className="flex w-full items-center gap-1.5 text-left text-xs font-medium text-danger">
                <AlertTriangle className="size-3.5" />
                <span className="flex-1">
                    {items.length} mensage{items.length > 1 ? 'ns' : 'm'} sem fluxo nos últimos 7 dias
                </span>
                <ChevronDown className={cn('size-3.5 transition', open && 'rotate-180')} />
            </button>
            {open ? (
                <ul className="mt-2 space-y-2">
                    {items.map((t) => (
                        <li key={t.id}>
                            <Link href={`/painel/${tenant?.slug}/conversas/${t.conversationId}`} className="block rounded-xl px-1 py-1 hover:bg-surface-2">
                                <div className="flex items-center gap-2 text-[11px] text-faint">
                                    <span className="min-w-0 flex-1 truncate">{t.conversationKey}</span>
                                    <span>{dateTime(t.at)}</span>
                                </div>
                                {t.text ? <div className="line-clamp-1 text-xs text-muted">“{t.text}”</div> : null}
                                <div className="line-clamp-2 text-xs text-danger">{t.error}</div>
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : null}
        </li>
    );
}

function AgentDot({ agent, size = 24 }: { agent?: AgentRef; size?: number }) {
    return agent ? (
        <AgentAvatar shape={agent.shape as AgentShape} color={agent.color} size={size} />
    ) : (
        <span className="inline-block shrink-0 rounded-full bg-surface-3" style={{ width: size, height: size }} />
    );
}

/** Texto transmitido ao vivo por passo (raciocínio e resposta parcial). */
type Live = Record<string, { thinking: string; text: string }>;

function ExecutionView({ detail, agents, canRerun, base }: { detail: Detail; agents: AgentRef[]; canRerun: boolean; base: string }) {
    const [events, setEvents] = useState<EventItem[]>(detail.events);
    const [live, setLive] = useState<Live>({});
    const [status, setStatus] = useState(detail.status);
    const [focus, setFocus] = useState<string | null>(null);
    const [tab, setTab] = useState<'grafo' | 'passo'>('grafo');
    const bottom = useRef<HTMLDivElement>(null);

    useExecutionChannel(detail.status === 'running' ? `execution.${detail.id}` : null, (e: ExecutionEventMessage) => {
        if (e.type === 'thinking.delta' || e.type === 'message.delta') {
            const stepId = String(e.payload.step_id);
            const text = String(e.payload.text ?? '');
            setLive((l) => {
                const cur = l[stepId] ?? { thinking: '', text: '' };
                return { ...l, [stepId]: e.type === 'thinking.delta' ? { ...cur, thinking: cur.thinking + text } : { ...cur, text: cur.text + text } };
            });
            return;
        }
        setEvents((list) => (e.seq !== null && list.some((x) => x.seq === e.seq) ? list : [...list, { seq: e.seq, type: e.type, payload: e.payload }]));
        if (e.type === 'execution.finished') {
            setStatus(String(e.payload.status) as Summary['status']);
            router.reload({ only: ['selected', 'executions'] });
        }
    });

    useEffect(() => {
        if (status === 'running') bottom.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, [events.length, live, status]);

    const byKey = useMemo(() => Object.fromEntries(agents.map((a) => [a.key, a])), [agents]);
    const byId = useMemo(() => Object.fromEntries(agents.map((a) => [a.id, a])), [agents]);
    const steps = useMemo(() => Object.fromEntries(detail.steps.map((s) => [s.id, s])), [detail.steps]);
    const focused = focus ? steps[focus] : null;

    return (
        <div className="flex min-w-0 flex-1">
            <section className="flex min-w-0 flex-1 flex-col">
                <header className="flex min-h-16 shrink-0 items-center gap-3 border-b border-line px-6">
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2 text-sm font-semibold">
                            {detail.conversationKey ?? 'Execução de teste'}
                            <Badge tone={STATUS[status].tone}>{STATUS[status].label}</Badge>
                            {detail.dryRun ? (
                                <Badge>
                                    <FlaskConical className="size-3" /> teste
                                </Badge>
                            ) : null}
                        </div>
                        <div className="truncate text-xs text-muted">
                            {detail.workflow ?? '—'} · {detail.steps.length} passos · {usd(detail.costMicros)}
                            {detail.durationMs !== null ? ` · ${ms(detail.durationMs)}` : ''} · {dateTime(detail.startedAt)}
                        </div>
                    </div>
                    {canRerun && status !== 'running' ? <Rerun detail={detail} base={base} /> : null}
                </header>

                <div className="scroll-thin min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-5">
                    {detail.incoming.map((m) => (
                        <div key={m.id} className="flex justify-end">
                            <div className="max-w-[75%] rounded-3xl rounded-br-lg bg-bubble-me px-4 py-2.5 text-sm whitespace-pre-wrap text-bubble-me-fg">{m.text || '(arquivo)'}</div>
                        </div>
                    ))}
                    {detail.files.length > 0 && !detail.steps.some((s) => s.nodeType === 'midia') ? <FileReadings files={detail.files} /> : null}
                    <Timeline files={detail.files} events={events} steps={steps} live={live} byKey={byKey} byId={byId} focus={focus} onFocus={(id) => { setFocus(id); setTab('passo'); }} running={status === 'running'} />
                    {status !== 'running' ? <Final detail={detail} /> : null}
                    {detail.reviews.length > 0 ? (
                        <section className="space-y-4 border-t border-dashed border-line pt-4">
                            <h3 className="text-xs font-medium text-faint uppercase">Supervisão deste atendimento</h3>
                            {detail.reviews.map((r) => (
                                <SupervisionReviewCard key={r.id} review={r} showExecution={false} />
                            ))}
                        </section>
                    ) : null}
                    <div ref={bottom} />
                </div>
            </section>

            <aside className="hidden w-[400px] shrink-0 flex-col border-l border-line lg:flex">
                <div className="border-b border-line p-3">
                    <Segmented value={tab} onChange={setTab} options={[{ value: 'grafo', label: 'Caminho no fluxo' }, { value: 'passo', label: 'Detalhe do passo' }]} />
                </div>
                {tab === 'grafo' ? (
                    <PathGraph detail={detail} events={events} agents={agents} onFocusNode={(nodeId) => {
                        const step = [...detail.steps].reverse().find((s) => s.nodeId === nodeId);
                        if (step) { setFocus(step.id); setTab('passo'); }
                    }} />
                ) : (
                    <StepDetail step={focused ?? null} agent={focused?.agentId ? byId[focused.agentId] : undefined} />
                )}
            </aside>
        </div>
    );
}

function Timeline({
    files,
    events,
    steps,
    live,
    byKey,
    byId,
    focus,
    onFocus,
    running,
}: {
    files: FileReading[];
    events: EventItem[];
    steps: Record<string, Step>;
    live: Live;
    byKey: Record<string, AgentRef>;
    byId: Record<string, AgentRef>;
    focus: string | null;
    onFocus: (stepId: string) => void;
    running: boolean;
}) {
    const items: React.ReactNode[] = [];
    const toolsByStep: Record<string, string[]> = {};
    for (const e of events) if (e.type === 'tool.called') (toolsByStep[String(e.payload.step_id)] ??= []).push(String(e.payload.tool));
    const finished = new Set(events.filter((e) => e.type === 'node.finished').map((e) => String(e.payload.step_id)));
    const agentOfStep: Record<string, string | null> = {};

    events.forEach((e, i) => {
        const p = e.payload;
        const key = `${e.type}-${e.seq ?? i}`;
        switch (e.type) {
            case 'execution.resumed':
                items.push(<SystemLine key={key} icon={<RotateCcw className="size-3.5" />}>Retomou com <Mention agent={byKey[String(p.agent)]} k={String(p.agent)} />, o responsável pela conversa</SystemLine>);
                break;
            case 'node.started': {
                const stepId = String(p.step_id);
                if (String(p.node_type) !== 'agente') break;
                agentOfStep[stepId] = p.agent_id ? String(p.agent_id) : null;
                // A fala aparece quando o passo termina (depois das consultas que ele fez); enquanto roda, fica aqui.
                if (finished.has(stepId)) break;
                const step = steps[stepId];
                const agent = (step?.agentId ? byId[step.agentId] : undefined) ?? (p.agent_id ? byId[String(p.agent_id)] : undefined);
                items.push(
                    <AgentTurn
                        key={key}
                        agent={agent}
                        step={step}
                        kind={(String(p.kind) as Step['kind']) || 'no'}
                        live={live[stepId]}
                        tools={toolsByStep[stepId] ?? []}
                        pending={!finished.has(stepId) && running}
                        focused={focus === stepId}
                        onFocus={() => onFocus(stepId)}
                    />,
                );
                break;
            }
            case 'node.finished': {
                const stepId = String(p.step_id);
                const step = steps[stepId];
                if (stepId in agentOfStep) {
                    const agentId = step?.agentId ?? agentOfStep[stepId];
                    items.push(
                        <AgentTurn
                            key={key}
                            agent={agentId ? byId[agentId] : undefined}
                            step={step}
                            kind={step?.kind ?? 'no'}
                            live={live[stepId]}
                            tools={toolsByStep[stepId] ?? []}
                            pending={false}
                            focused={focus === stepId}
                            onFocus={() => onFocus(stepId)}
                        />,
                    );
                    break;
                }
                if (!step || step.nodeType === 'resposta') break;
                items.push(
                    <SystemLine key={key} icon={<NodeIcon type={step.nodeType} />} onClick={() => onFocus(step.id)} tone={step.status === 'erro' ? 'danger' : undefined}>
                        {NODE_META[step.nodeType].label}: {describeNode(step)}
                    </SystemLine>,
                );
                // Os dados de cada arquivo ficam abertos, logo depois da leitura (uma vez só).
                if (step.nodeType === 'midia' && files.length > 0 && !items.some((item) => (item as React.ReactElement).key === 'arquivos')) {
                    items.push(<FileReadings key="arquivos" files={files} />);
                }
                break;
            }
            case 'agent.mention':
                items.push(
                    <div key={key} className="flex gap-3">
                        <AgentDot agent={byKey[String(p.from)]} size={36} />
                        <div className="min-w-0 space-y-1">
                            <div className="text-sm font-semibold">
                                {byKey[String(p.from)]?.name ?? String(p.from)} <span className="text-xs font-normal text-faint">consultou</span>
                            </div>
                            <div className="w-fit rounded-3xl rounded-tl-lg bg-[#8b5cf6]/10 px-4 py-2 text-sm">
                                <span className="mr-1 inline-flex items-center gap-0.5 font-medium text-[#8b5cf6]">
                                    <AtSign className="size-3.5" />
                                    {byKey[String(p.to)]?.name ?? String(p.to)}
                                </span>
                                {String(p.text)}
                            </div>
                        </div>
                    </div>,
                );
                break;
            case 'agent.transfer':
                items.push(
                    <SystemLine key={key} icon={<ArrowRightLeft className="size-3.5" />} tone="accent">
                        <Mention agent={byKey[String(p.from)]} k={String(p.from)} /> passou a vez para <Mention agent={byKey[String(p.to)]} k={String(p.to)} />
                        {p.summary ? <span className="block pt-1 text-muted">“{String(p.summary)}”</span> : null}
                    </SystemLine>,
                );
                break;
            case 'stage.changed':
                items.push(
                    <SystemLine key={key} icon={<Tag className="size-3.5" />}>
                        Etapa: {p.from ? <b>{String(p.from)}</b> : 'nenhuma'} → <b>{String(p.to)}</b>
                        {p.reason ? <span className="text-muted"> · {String(p.reason)}</span> : null}
                    </SystemLine>,
                );
                break;
            case 'agent.retry':
                items.push(<SystemLine key={key} icon={<AlertTriangle className="size-3.5" />} tone="warning">Saída fora do formato; nova tentativa: {String(p.reason)}</SystemLine>);
                break;
            case 'agent.fallback':
                items.push(<SystemLine key={key} icon={<AlertTriangle className="size-3.5" />} tone="warning">Modelo principal falhou ({String(p.error)}); usando {String(p.model)}</SystemLine>);
                break;
            case 'validation.rewrite':
                items.push(<SystemLine key={key} icon={<AlertTriangle className="size-3.5" />} tone="warning">Validador pediu reescrita a <Mention agent={byKey[String(p.agent)]} k={String(p.agent)} /></SystemLine>);
                break;
            case 'node.error_exit':
                items.push(<SystemLine key={key} icon={<CircleX className="size-3.5" />} tone="danger">{String(p.message)}{p.next ? ' — seguindo pela saída de erro' : ''}</SystemLine>);
                break;
        }
    });

    return <>{items}</>;
}

function NodeIcon({ type }: { type: NodeType }) {
    const Icon = NODE_META[type].icon;
    return <Icon className="size-3.5" />;
}

function describeNode(step: Step): string {
    const out = step.output ?? {};
    switch (step.nodeType) {
        case 'condicao':
            return `seguiu por “${String(out.saida ?? out.regra ?? 'senão')}”`;
        case 'conhecimento':
            return `${String(out.trechos ?? 0)} trecho(s) encontrados`;
        case 'midia':
            return `${Number(out.arquivos ?? 0) === 1 ? '1 leitura' : `${Number(out.arquivos ?? 0)} leituras`} · dados usados no atendimento: ${Array.isArray(out.campos_aplicados) ? out.campos_aplicados.length : 0}`;
        case 'validador':
            return Array.isArray(out.violacoes) && out.violacoes.length ? `${out.violacoes.length} problema(s)` : 'aprovado';
        case 'transformar':
            return 'valores definidos';
        case 'bitrix':
            return out.agendado ? 'envio agendado' : `não enviado: ${String(out.motivo ?? '')}`;
        default:
            return step.status;
    }
}

function Mention({ agent, k }: { agent?: AgentRef; k: string }) {
    return (
        <span className="inline-flex items-center gap-1 font-medium">
            {agent ? <AgentAvatar shape={agent.shape as AgentShape} color={agent.color} size={16} /> : null}@{agent?.name ?? k}
        </span>
    );
}

function SystemLine({ icon, children, tone, onClick }: { icon: React.ReactNode; children: React.ReactNode; tone?: 'accent' | 'warning' | 'danger'; onClick?: () => void }) {
    const Tag = onClick ? 'button' : 'div';
    return (
        <Tag
            onClick={onClick}
            className={cn(
                'mx-auto flex max-w-[85%] items-start gap-2 rounded-2xl px-3 py-1.5 text-left text-xs',
                tone === 'accent' ? 'bg-accent/10 text-fg' : tone === 'warning' ? 'bg-warning/10 text-warning' : tone === 'danger' ? 'bg-danger/10 text-danger' : 'bg-surface-2 text-muted',
                onClick && 'hover:opacity-80',
            )}
        >
            <span className="mt-px shrink-0">{icon}</span>
            <span>{children}</span>
        </Tag>
    );
}

function AgentTurn({
    agent,
    step,
    kind,
    live,
    tools,
    pending,
    focused,
    onFocus,
}: {
    agent?: AgentRef;
    step?: Step;
    kind: Step['kind'];
    live?: { thinking: string; text: string };
    tools: string[];
    pending: boolean;
    focused: boolean;
    onFocus: () => void;
}) {
    const [showThinking, setShowThinking] = useState(false);
    const thinking = step?.reasoning ?? live?.thinking ?? '';
    const out = step?.output ?? null;
    const messages = Array.isArray(out?.mensagens) ? (out.mensagens as string[]) : [];
    const answer = typeof out?.resposta === 'string' ? out.resposta : null;

    return (
        <div className={cn('flex gap-3 rounded-3xl p-1 transition', focused && 'bg-surface-2/60')}>
            <AgentDot agent={agent} size={36} />
            <div className="min-w-0 flex-1 space-y-2">
                <button type="button" onClick={onFocus} className="flex items-center gap-2 text-sm">
                    <span className="font-semibold">{agent?.name ?? 'Agente'}</span>
                    {KIND_LABEL[kind] ? <Badge tone={kind === 'contingencia' ? 'warning' : 'neutral'}>{KIND_LABEL[kind]}</Badge> : null}
                    {step && !pending ? (
                        <span className="text-[11px] text-faint">
                            {ms(step.latencyMs)} · {tokens(step.inputTokens + step.outputTokens)} tokens · {usd(step.costMicros)}
                        </span>
                    ) : null}
                    {pending ? <Loader2 className="size-3.5 animate-spin text-accent" /> : null}
                </button>

                {thinking !== '' ? (
                    <div className="rounded-2xl border border-line">
                        <button type="button" onClick={() => setShowThinking((v) => !v)} className="flex w-full items-center gap-2 px-3 py-2 text-xs text-muted">
                            <Brain className={cn('size-3.5', pending && 'animate-pulse text-accent')} />
                            {pending && !step?.reasoning ? 'Pensando…' : 'Raciocínio'}
                            <ChevronDown className={cn('ml-auto size-3.5 transition', (showThinking || pending) && 'rotate-180')} />
                        </button>
                        {showThinking || pending ? <p className="scroll-thin max-h-60 overflow-y-auto px-3 pb-3 text-xs leading-relaxed whitespace-pre-wrap text-muted">{thinking}</p> : null}
                    </div>
                ) : null}

                {tools.length > 0 ? (
                    <div className="flex flex-wrap gap-1.5">
                        {tools.map((t, i) => (
                            <span key={i} className="inline-flex items-center gap-1 rounded-full bg-surface-2 px-2 py-0.5 text-[11px] text-muted">
                                <Wrench className="size-3" /> {t}
                            </span>
                        ))}
                    </div>
                ) : null}

                {pending && live?.text && kind === 'consulta' ? <Bubble>{live.text}</Bubble> : null}
                {pending && live?.text && kind !== 'consulta' ? <p className="text-xs text-faint">redigindo…</p> : null}
                {answer ? <Bubble>{answer}</Bubble> : null}
                {messages.map((m, i) => (
                    <Bubble key={i} draft>
                        {m}
                    </Bubble>
                ))}
                {out && typeof out.notas === 'string' && out.notas !== '' ? <p className="text-xs text-muted italic">nota: {out.notas}</p> : null}
                {step?.error ? <p className="text-xs text-danger">{step.error}</p> : null}
            </div>
        </div>
    );
}

function Bubble({ children, draft }: { children: React.ReactNode; draft?: boolean }) {
    return (
        <div className={cn('w-fit max-w-[90%] rounded-3xl rounded-tl-lg px-4 py-2.5 text-sm whitespace-pre-wrap', draft ? 'bg-bubble' : 'bg-surface-2')}>
            {children}
        </div>
    );
}

function Final({ detail }: { detail: Detail }) {
    const messages = detail.output?.mensagens ?? [];
    if (detail.status === 'falhou' || detail.error) {
        return (
            <div className="rounded-3xl border border-danger/30 bg-danger/5 p-4 text-sm">
                <div className="flex items-center gap-2 font-medium text-danger">
                    <CircleX className="size-4" /> A execução falhou
                </div>
                <p className="mt-1 text-muted">{detail.error}</p>
            </div>
        );
    }
    return (
        <div className="rounded-3xl border border-line p-4">
            <div className="mb-2 flex items-center gap-2 text-xs font-medium text-muted">
                {messages.length > 0 ? <CircleCheck className="size-4 text-success" /> : <Clock className="size-4" />}
                {messages.length > 0 ? 'Enviado ao cliente' : 'Nada foi enviado ao cliente'}
                {detail.dryRun ? ' (teste: não entregue)' : ''}
            </div>
            <div className="space-y-2">
                {messages.map((m, i) => (
                    <div key={i} className="flex items-start gap-2">
                        <MessageSquareReply className="mt-2.5 size-3.5 text-faint" />
                        <Bubble>{m}</Bubble>
                    </div>
                ))}
            </div>
        </div>
    );
}

function PathGraph({ detail, events, agents, onFocusNode }: { detail: Detail; events: EventItem[]; agents: AgentRef[]; onFocusNode: (nodeId: string) => void }) {
    const { nodes, edges } = useMemo(() => {
        if (!detail.graph) return { nodes: [], edges: [] };
        const run: Record<string, NodeRunState> = {};
        const order: Record<string, number[]> = {};
        const sequence: string[] = [];
        const stepNode: Record<string, string> = {};
        let n = 0;
        for (const e of events) {
            const nodeId = e.payload.node_id ? String(e.payload.node_id) : null;
            if (e.type === 'node.started' && nodeId) {
                stepNode[String(e.payload.step_id)] = nodeId;
                run[nodeId] = 'running';
                (order[nodeId] ??= []).push(++n);
                if (sequence[sequence.length - 1] !== nodeId) sequence.push(nodeId);
            }
            if (e.type === 'node.finished' && nodeId) run[nodeId] = e.payload.status === 'erro' ? 'erro' : 'ok';
        }
        const walked = new Set<string>();
        const gatilho = detail.graph.nodes.find((x) => x.type === 'gatilho');
        if (gatilho && sequence[0]) walked.add(`${gatilho.id}>${sequence[0]}`);
        for (let i = 1; i < sequence.length; i++) walked.add(`${sequence[i - 1]}>${sequence[i]}`);
        return {
            nodes: toRfNodes(detail.graph, agents, { run, order, readOnly: true }),
            edges: toRfEdges(detail.graph, { walked }),
        };
    }, [detail.graph, events, agents]);

    if (!detail.graph) return <p className="p-4 text-sm text-muted">Sem grafo gravado.</p>;
    return (
        <div className="min-h-0 flex-1">
            <ReactFlowProvider>
                <ReactFlow
                    nodes={nodes}
                    edges={edges}
                    nodeTypes={nodeTypes}
                    nodesDraggable={false}
                    nodesConnectable={false}
                    onNodeClick={(_, node) => onFocusNode(node.id)}
                    fitView
                    fitViewOptions={{ padding: 0.2 }}
                    minZoom={0.2}
                    proOptions={{ hideAttribution: true }}
                >
                    <Background variant={BackgroundVariant.Dots} gap={18} size={1.2} color="var(--canvas-dot)" />
                </ReactFlow>
            </ReactFlowProvider>
        </div>
    );
}

function StepDetail({ step, agent }: { step: Step | null; agent?: AgentRef }) {
    if (!step) return <p className="p-4 text-sm text-muted">Clique num agente na conversa ou num nó do fluxo para ver o contexto que ele recebeu e o que devolveu.</p>;
    const context = typeof step.input?.contexto === 'string' ? step.input.contexto : null;
    return (
        <div className="scroll-thin min-h-0 flex-1 space-y-4 overflow-y-auto p-4 text-sm">
            <div className="flex items-center gap-2">
                {agent ? <AgentAvatar shape={agent.shape as AgentShape} color={agent.color} size={28} /> : <NodeIcon type={step.nodeType} />}
                <div>
                    <div className="font-semibold">{agent?.name ?? NODE_META[step.nodeType].label}</div>
                    <div className="text-xs text-muted">
                        passo {step.seq} · {step.status} · {ms(step.latencyMs)} · {usd(step.costMicros)}
                    </div>
                </div>
            </div>
            {step.error ? <p className="rounded-2xl bg-danger/10 p-3 text-xs text-danger">{step.error}</p> : null}
            {context ? <Block title="Contexto recebido">{context}</Block> : step.input ? <Block title="Entrada">{JSON.stringify(step.input, null, 2)}</Block> : null}
            {step.toolCalls?.length ? <Block title="Ferramentas">{JSON.stringify(step.toolCalls, null, 2)}</Block> : null}
            {step.output ? <Block title="Saída">{JSON.stringify(step.output, null, 2)}</Block> : null}
        </div>
    );
}

function Block({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <div>
            <div className="mb-1 text-[11px] font-semibold tracking-wide text-faint uppercase">{title}</div>
            <pre className="scroll-thin max-h-96 overflow-auto rounded-2xl bg-surface-2 p-3 font-mono text-[11px] leading-relaxed whitespace-pre-wrap">{children}</pre>
        </div>
    );
}

function Rerun({ detail, base }: { detail: Detail; base: string }) {
    const [busy, setBusy] = useState(false);
    const latest = detail.currentVersionId && detail.currentVersionId !== detail.workflowVersionId;
    const go = (versao?: string | null) => {
        setBusy(true);
        router.post(`${base}/${detail.id}/reexecutar`, versao ? { versao } : {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    return (
        <div className="flex gap-2">
            {latest ? (
                <Button size="sm" variant="secondary" disabled={busy} onClick={() => go(detail.currentVersionId)}>
                    <RotateCcw className="size-4" /> Testar na versão atual
                </Button>
            ) : null}
            <IconButton label="Reexecutar em teste com a mesma versão" disabled={busy} onClick={() => go(null)}>
                {busy ? <Loader2 className="size-4 animate-spin" /> : <RotateCcw className="size-4" />}
            </IconButton>
        </div>
    );
}
