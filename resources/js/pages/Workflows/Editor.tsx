import { Link, router } from '@inertiajs/react';
import {
    addEdge,
    Background,
    BackgroundVariant,
    type Connection,
    Controls,
    type Edge,
    MiniMap,
    type OnSelectionChangeParams,
    ReactFlow,
    ReactFlowProvider,
    useEdgesState,
    useNodesState,
    useReactFlow,
} from '@xyflow/react';
import { Activity, AlertTriangle, ArrowLeft, Check, CircleDot, History, Loader2, Plus, Power, Rocket, RotateCcw, Trash2, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { Dialog } from '@/components/Dialog';
import { edgeKindFromHandle, fromRf, toRfEdge, toRfEdges, toRfNode, toRfNodes } from '@/components/flow/convert';
import { type FlowRfNode, nodeTypes } from '@/components/flow/FlowNode';
import { Switch } from '@/components/Switch';
import { Badge, Button, Field, IconButton, Input, Segmented, Select, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, ms, usd } from '@/lib/format';
import {
    type AgentRef,
    CONDITION_FIELDS,
    EDGE_META,
    FIELD_TYPE_LABEL,
    type FieldDef,
    type GraphData,
    type GraphNode,
    NODE_META,
    type NodeType,
    OPERATOR_LABEL,
    PALETTE,
    type Rule,
    rules,
    slug,
    STAGE_COLORS,
    type Stage,
    uid,
} from '@/lib/graph';
import { postForm, sendJson } from '@/lib/http';
import { usePage } from '@inertiajs/react';

interface Problem {
    node: string | null;
    message: string;
}

interface VersionItem {
    id: string;
    version: number;
    notes: string | null;
    publishedBy: string;
    createdAt: string;
    current: boolean;
}

interface Props {
    workflow: {
        id: string;
        name: string;
        description: string;
        active: boolean;
        publishedVersionId: string | null;
        graph: GraphData;
        draftChanged: boolean;
        updatedAt: string;
    };
    viewing: { id: string; version: number; graph: GraphData } | null;
    problems: Problem[];
    versions: VersionItem[];
    agents: AgentRef[];
    parameters: { key: string; default: unknown }[];
    fieldTypes: string[];
    operators: string[];
    canEdit: boolean;
    executions: FlowExecution[];
}

interface FlowExecution {
    id: string;
    status: 'running' | 'ok' | 'sem_resposta' | 'falhou' | 'descartada';
    dryRun: boolean;
    version: number | null;
    conversationKey: string | null;
    agent: string | null;
    costMicros: number;
    durationMs: number | null;
    error: string | null;
    preview: string | null;
    startedAt: string;
}

const RUN_STATUS: Record<FlowExecution['status'], { label: string; tone: 'neutral' | 'success' | 'danger' | 'warning' | 'accent' }> = {
    running: { label: 'Em execução', tone: 'accent' },
    ok: { label: 'Respondeu', tone: 'success' },
    sem_resposta: { label: 'Sem resposta', tone: 'neutral' },
    falhou: { label: 'Falhou', tone: 'danger' },
    descartada: { label: 'Descartada', tone: 'warning' },
};

type SaveState = 'saved' | 'dirty' | 'saving' | 'error';

export default function WorkflowEditor(props: Props) {
    return (
        <ReactFlowProvider>
            <Editor {...props} />
        </ReactFlowProvider>
    );
}

function Editor({ workflow, viewing, problems: initialProblems, versions, agents, parameters, fieldTypes, operators, canEdit, executions }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/fluxos`;
    const url = `${base}/${workflow.id}`;
    const readOnly = !canEdit || viewing !== null;
    const source = viewing?.graph ?? workflow.graph;

    const [meta, setMeta] = useState<Omit<GraphData, 'nodes' | 'edges'>>({
        stages: source.stages,
        fields: source.fields,
        params: Array.isArray(source.params) ? {} : source.params,
    });
    const [problems, setProblems] = useState<Problem[]>(initialProblems);
    const problemByNode = useMemo(() => {
        const map: Record<string, string> = {};
        for (const p of problems) if (p.node && !map[p.node]) map[p.node] = p.message;
        return map;
    }, [problems]);

    const [nodes, setNodes, onNodesChange] = useNodesState<FlowRfNode>(toRfNodes(source, agents, { problems: problemByNode, readOnly }));
    const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>(toRfEdges(source));
    const [selection, setSelection] = useState<{ node: string | null; edge: string | null }>({ node: null, edge: null });
    const [save, setSave] = useState<SaveState>('saved');
    const [draftChanged, setDraftChanged] = useState(workflow.draftChanged);
    const [name, setName] = useState(workflow.name);
    const [dialog, setDialog] = useState<'publish' | 'versions' | 'executions' | null>(null);
    const { screenToFlowPosition } = useReactFlow();
    const first = useRef(true);

    // Problemas do validador nos nós.
    useEffect(() => {
        setNodes((ns) => ns.map((n) => ({ ...n, data: { ...n.data, problem: problemByNode[n.id] ?? null } })));
    }, [problemByNode, setNodes]);

    // Autosave do rascunho (debounce) a cada mudança estrutural.
    const graph = useMemo(() => fromRf(nodes, edges, { nodes: [], edges: [], ...meta }), [nodes, edges, meta]);
    const serialized = useMemo(() => JSON.stringify(graph), [graph]);
    useEffect(() => {
        if (readOnly) return;
        if (first.current) {
            first.current = false;
            return;
        }
        setSave('dirty');
        const timer = window.setTimeout(async () => {
            setSave('saving');
            const res = await sendJson<{ problems: Problem[]; draftChanged: boolean }>('PUT', url, { graph: JSON.parse(serialized) });
            if (res.ok) {
                setProblems(res.data.problems);
                setDraftChanged(res.data.draftChanged);
                setSave('saved');
            } else {
                setSave('error');
            }
        }, 700);
        return () => window.clearTimeout(timer);
    }, [serialized, readOnly, url]);

    const onConnect = useCallback(
        (c: Connection) => {
            const kind = edgeKindFromHandle(c.sourceHandle);
            const edge = toRfEdge({ id: uid('e'), source: c.source, target: c.target, sourceHandle: kind === 'fluxo' ? (c.sourceHandle ?? 'saida') : 'saida', type: kind });
            setEdges((es) => {
                // Uma saída de fluxo liga a um só nó: substitui a anterior.
                const filtered = kind === 'fluxo' ? es.filter((e) => !(e.source === c.source && e.sourceHandle === edge.sourceHandle)) : es;
                return addEdge(edge, filtered);
            });
        },
        [setEdges],
    );

    const isValidConnection = useCallback(
        (c: Connection | Edge) => {
            if (c.source === c.target) return false;
            const kind = edgeKindFromHandle(c.sourceHandle);
            const target = nodes.find((n) => n.id === c.target);
            if (!target || target.data.kind === 'gatilho') return false;
            if (kind !== 'fluxo') return target.data.kind === 'agente' && c.targetHandle === 'in-agente';
            return c.targetHandle !== 'in-agente';
        },
        [nodes],
    );

    const addNode = useCallback(
        (type: NodeType, position: { x: number; y: number }, data: Record<string, unknown> = {}) => {
            const node: GraphNode = { id: uid(type === 'agente' ? 'a' : type.slice(0, 4)), type, position, data: defaults(type, data) };
            setNodes((ns) => [...ns.map((n) => ({ ...n, selected: false })), { ...toRfNode(node, agents), selected: true }]);
            setSelection({ node: node.id, edge: null });
        },
        [agents, setNodes],
    );

    const onDrop = (event: React.DragEvent) => {
        event.preventDefault();
        const raw = event.dataTransfer.getData('application/x-ane-node');
        if (!raw) return;
        const { type, agentId } = JSON.parse(raw) as { type: NodeType; agentId?: string };
        addNode(type, screenToFlowPosition({ x: event.clientX - 120, y: event.clientY - 30 }), agentId ? { agent_id: agentId } : {});
    };

    const updateNodeData = (id: string, patch: Record<string, unknown>) => {
        setNodes((ns) =>
            ns.map((n) => {
                if (n.id !== id) return n;
                const data = { ...n.data.data, ...patch };
                const fresh = toRfNode({ id: n.id, type: n.data.kind, position: n.position, data }, agents, { problems: problemByNode });
                return { ...n, data: fresh.data };
            }),
        );
    };

    const onSelectionChange = useCallback(({ nodes: ns, edges: es }: OnSelectionChangeParams) => {
        setSelection({ node: ns[0]?.id ?? null, edge: ns.length === 0 ? (es[0]?.id ?? null) : null });
    }, []);

    const selectedNode = nodes.find((n) => n.id === selection.node) ?? null;
    const selectedEdge = edges.find((e) => e.id === selection.edge) ?? null;
    const usedAgents = new Set(nodes.filter((n) => n.data.kind === 'agente').map((n) => n.data.data.agent_id as string));

    const rename = () => {
        if (name.trim() === '' || name === workflow.name) return;
        void sendJson('PUT', url, { name });
    };

    return (
        <AppLayout
            title={workflow.name}
            header={
                <>
                    <IconButton label="Voltar para os fluxos" onClick={() => router.visit(base)}>
                        <ArrowLeft className="size-4" />
                    </IconButton>
                    <div className="min-w-0 flex-1">
                        <input
                            value={name}
                            disabled={readOnly}
                            onChange={(e) => setName(e.target.value)}
                            onBlur={rename}
                            className="w-full max-w-md truncate bg-transparent text-base font-semibold outline-none disabled:opacity-100"
                            aria-label="Nome do fluxo"
                        />
                        <div className="flex items-center gap-2 text-xs text-muted">
                            {workflow.active ? <Badge tone="success">Ativo</Badge> : <Badge>Inativo</Badge>}
                            {viewing ? (
                                <Badge tone="accent">Vendo a versão {viewing.version}</Badge>
                            ) : draftChanged ? (
                                <Badge tone="warning">Rascunho com alterações</Badge>
                            ) : (
                                <Badge>Publicado</Badge>
                            )}
                            {!readOnly ? <SaveIndicator state={save} /> : null}
                        </div>
                    </div>
                    {viewing ? (
                        <>
                            {canEdit ? (
                                <Button variant="secondary" size="sm" onClick={() => router.post(`${url}/versoes/${viewing.id}/restaurar`)}>
                                    <RotateCcw className="size-4" /> Restaurar no rascunho
                                </Button>
                            ) : null}
                            <Button variant="ghost" size="sm" onClick={() => router.visit(url)}>
                                <X className="size-4" /> Fechar versão
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button variant="ghost" size="sm" onClick={() => setDialog('executions')}>
                                <Activity className="size-4" /> Execuções{executions.length > 0 ? ` (${executions.length}${executions.length >= 20 ? '+' : ''})` : ''}
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => setDialog('versions')}>
                                <History className="size-4" /> Versões
                            </Button>
                            {canEdit && !workflow.active && workflow.publishedVersionId ? (
                                <Button variant="secondary" size="sm" onClick={() => router.post(`${url}/ativar`)}>
                                    <Power className="size-4" /> Ativar
                                </Button>
                            ) : null}
                            {canEdit ? (
                                <Button size="sm" disabled={save === 'saving' || save === 'dirty'} onClick={() => setDialog('publish')}>
                                    <Rocket className="size-4" /> Publicar
                                </Button>
                            ) : null}
                        </>
                    )}
                </>
            }
        >
            <div className="flex h-full min-h-0">
                {!readOnly ? <Palette agents={agents} used={usedAgents} /> : null}

                <div className="relative min-w-0 flex-1" onDragOver={(e) => e.preventDefault()} onDrop={onDrop}>
                    <ReactFlow
                        nodes={nodes}
                        edges={edges}
                        nodeTypes={nodeTypes}
                        onNodesChange={onNodesChange}
                        onEdgesChange={onEdgesChange}
                        onConnect={onConnect}
                        isValidConnection={isValidConnection}
                        onSelectionChange={onSelectionChange}
                        nodesDraggable={!readOnly}
                        nodesConnectable={!readOnly}
                        elementsSelectable
                        deleteKeyCode={readOnly ? null : ['Backspace', 'Delete']}
                        fitView
                        fitViewOptions={{ padding: 0.25, maxZoom: 1 }}
                        proOptions={{ hideAttribution: true }}
                    >
                        <Background variant={BackgroundVariant.Dots} gap={20} size={1.4} color="var(--canvas-dot)" />
                        <Controls showInteractive={false} />
                        <MiniMap pannable zoomable className="!rounded-2xl !border !border-line" nodeColor={(n) => NODE_META[(n as FlowRfNode).data.kind].tint} />
                    </ReactFlow>
                    <Legend />
                </div>

                <aside className="scroll-thin w-[380px] shrink-0 overflow-y-auto border-l border-line">
                    {selectedNode ? (
                        <NodeInspector
                            key={selectedNode.id}
                            node={selectedNode}
                            agents={agents}
                            used={usedAgents}
                            meta={meta}
                            operators={operators}
                            readOnly={readOnly}
                            problem={problemByNode[selectedNode.id] ?? null}
                            onChange={(patch) => updateNodeData(selectedNode.id, patch)}
                            onDelete={() => {
                                setNodes((ns) => ns.filter((n) => n.id !== selectedNode.id));
                                setEdges((es) => es.filter((e) => e.source !== selectedNode.id && e.target !== selectedNode.id));
                            }}
                        />
                    ) : selectedEdge ? (
                        <EdgeInspector edge={selectedEdge} nodes={nodes} readOnly={readOnly} onDelete={() => setEdges((es) => es.filter((e) => e.id !== selectedEdge.id))} />
                    ) : (
                        <FlowSettings meta={meta} setMeta={setMeta} parameters={parameters} fieldTypes={fieldTypes} problems={problems} readOnly={readOnly} onFocus={(id) => {
                            setNodes((ns) => ns.map((n) => ({ ...n, selected: n.id === id })));
                            setSelection({ node: id, edge: null });
                        }} />
                    )}
                </aside>
            </div>

            <PublishDialog open={dialog === 'publish'} onClose={() => setDialog(null)} url={url} problems={problems} />
            <Dialog open={dialog === 'versions'} onOpenChange={(o) => setDialog(o ? 'versions' : null)} title="Versões publicadas" description="Cada publicação é imutável. Abra uma versão para ver o grafo ou restaurá-la no rascunho.">
                {versions.length === 0 ? <p className="text-sm text-muted">Nenhuma versão publicada ainda.</p> : null}
                <ul className="space-y-2">
                    {versions.map((v) => (
                        <li key={v.id}>
                            <Link href={`${url}?versao=${v.id}`} className="block rounded-2xl border border-line p-3 transition hover:bg-surface-2" onClick={() => setDialog(null)}>
                                <div className="flex items-center gap-2 text-sm font-medium">
                                    v{v.version} {v.current ? <Badge tone="success">publicada</Badge> : null}
                                    <span className="ml-auto text-xs font-normal text-faint">{dateTime(v.createdAt)}</span>
                                </div>
                                <div className="text-xs text-muted">{v.notes || 'Sem notas'} · {v.publishedBy}</div>
                            </Link>
                        </li>
                    ))}
                </ul>
            </Dialog>
            <Dialog
                open={dialog === 'executions'}
                onOpenChange={(o) => setDialog(o ? 'executions' : null)}
                title="Execuções deste fluxo"
                description="As mais recentes, de todas as versões. Abra uma para ver a conversa entre os agentes, o caminho no fluxo, o raciocínio e o resultado."
            >
                {executions.length === 0 ? (
                    <p className="rounded-2xl border border-dashed border-line p-4 text-sm text-muted">
                        Este fluxo ainda não rodou. Ele roda quando está <b>ativo</b> e chega uma mensagem (do simulador ou de um cliente), ou numa reexecução de teste.
                        {workflow.active ? null : ' Hoje ele está inativo.'}
                    </p>
                ) : null}
                <ul className="scroll-thin max-h-[60vh] space-y-2 overflow-y-auto">
                    {executions.map((e) => (
                        <li key={e.id}>
                            <Link href={`/painel/${tenant?.slug}/execucoes/${e.id}`} className="block rounded-2xl border border-line p-3 transition hover:bg-surface-2">
                                <div className="flex items-center gap-2 text-sm">
                                    <Badge tone={RUN_STATUS[e.status].tone}>{RUN_STATUS[e.status].label}</Badge>
                                    {e.dryRun ? <Badge>teste</Badge> : null}
                                    {e.version ? <span className="text-xs text-muted">v{e.version}</span> : null}
                                    <span className="min-w-0 flex-1 truncate text-xs text-muted">{e.conversationKey ?? ''}</span>
                                    <span className="text-xs text-faint">{dateTime(e.startedAt)}</span>
                                </div>
                                <div className={cn('mt-1 line-clamp-2 text-xs', e.error ? 'text-danger' : 'text-fg')}>{e.error ?? e.preview ?? '—'}</div>
                                <div className="mt-1 text-[11px] text-faint">
                                    {e.agent ? `respondeu: ${agents.find((a) => a.key === e.agent)?.name ?? e.agent} · ` : ''}
                                    {e.durationMs !== null ? `${ms(e.durationMs)} · ` : ''}
                                    {usd(e.costMicros)}
                                </div>
                            </Link>
                        </li>
                    ))}
                </ul>
                <div className="mt-3 flex justify-end">
                    <Link href={`/painel/${tenant?.slug}/execucoes?fluxo=${workflow.id}`} className="text-sm text-accent hover:underline">
                        Ver todas no histórico de execuções
                    </Link>
                </div>
            </Dialog>
        </AppLayout>
    );
}

function defaults(type: NodeType, data: Record<string, unknown>): Record<string, unknown> {
    switch (type) {
        case 'condicao':
            return { regras: [{ id: uid('r'), campo: 'etapa', operador: 'igual', valor: '' }], ...data };
        case 'validador':
            return { tentativas: 1, permite_pedir_documentos: true, ...data };
        case 'transformar':
            return { atribuicoes: [], ...data };
        default:
            return data;
    }
}

function SaveIndicator({ state }: { state: SaveState }) {
    if (state === 'saving' || state === 'dirty') {
        return (
            <span className="inline-flex items-center gap-1">
                <Loader2 className="size-3 animate-spin" /> Salvando
            </span>
        );
    }
    if (state === 'error') return <span className="text-danger">Não foi possível salvar</span>;
    return (
        <span className="inline-flex items-center gap-1">
            <Check className="size-3" /> Rascunho salvo
        </span>
    );
}

function Legend() {
    return (
        <div className="pointer-events-none absolute top-3 left-3 flex gap-3 rounded-full border border-line bg-surface/90 px-3 py-1.5 text-[11px] text-muted shadow-soft backdrop-blur">
            {(['fluxo', 'transferencia', 'consulta'] as const).map((k) => (
                <span key={k} className="inline-flex items-center gap-1.5">
                    <span className="inline-block h-0.5 w-5" style={{ background: EDGE_META[k].color, borderTop: EDGE_META[k].dashed ? `2px dashed ${EDGE_META[k].color}` : undefined }} />
                    {EDGE_META[k].label}
                </span>
            ))}
            <span className="inline-flex items-center gap-1.5">
                <span className="inline-block h-0.5 w-5 border-t-2 border-dashed border-danger" /> Erro
            </span>
        </div>
    );
}

function Palette({ agents, used }: { agents: AgentRef[]; used: Set<string> }) {
    const drag = (event: React.DragEvent, payload: { type: NodeType; agentId?: string }) => {
        event.dataTransfer.setData('application/x-ane-node', JSON.stringify(payload));
        event.dataTransfer.effectAllowed = 'move';
    };
    return (
        <aside className="scroll-thin w-60 shrink-0 space-y-5 overflow-y-auto border-r border-line p-3">
            <div>
                <div className="px-1 pb-2 text-[11px] font-semibold tracking-wide text-faint uppercase">Agentes</div>
                <ul className="space-y-1">
                    {agents.map((a) => (
                        <li
                            key={a.id}
                            draggable={!used.has(a.id)}
                            onDragStart={(e) => drag(e, { type: 'agente', agentId: a.id })}
                            className={cn(
                                'flex items-center gap-2 rounded-xl px-2 py-1.5 text-sm',
                                used.has(a.id) ? 'opacity-45' : 'cursor-grab hover:bg-surface-2 active:cursor-grabbing',
                            )}
                            title={used.has(a.id) ? 'Já está no fluxo' : 'Arraste para o quadro'}
                        >
                            <AgentAvatar shape={a.shape} color={a.color} size={26} />
                            <span className="min-w-0 flex-1 truncate">{a.name}</span>
                            {!a.published ? <CircleDot className="size-3 text-warning" aria-label="Não publicado" /> : null}
                        </li>
                    ))}
                    {agents.length === 0 ? <li className="px-1 text-xs text-muted">Crie agentes na tela Agentes.</li> : null}
                </ul>
            </div>
            <div>
                <div className="px-1 pb-2 text-[11px] font-semibold tracking-wide text-faint uppercase">Nós</div>
                <ul className="space-y-1">
                    {PALETTE.filter((t) => t !== 'agente').map((type) => {
                        const meta = NODE_META[type];
                        const Icon = meta.icon;
                        return (
                            <li
                                key={type}
                                draggable
                                onDragStart={(e) => drag(e, { type })}
                                className="flex cursor-grab items-start gap-2 rounded-xl px-2 py-1.5 hover:bg-surface-2 active:cursor-grabbing"
                            >
                                <span className="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-lg text-white" style={{ background: meta.tint }}>
                                    <Icon className="size-3.5" />
                                </span>
                                <span className="min-w-0">
                                    <span className="block text-sm">{meta.label}</span>
                                    <span className="block text-[11px] leading-snug text-muted">{meta.hint}</span>
                                </span>
                            </li>
                        );
                    })}
                </ul>
            </div>
            <p className="px-1 text-[11px] leading-relaxed text-faint">
                Ligue a saída (direita) de um nó à entrada do próximo. Nos agentes, as alças de baixo ligam a outro agente: azul passa a vez, roxa permite consultar.
            </p>
        </aside>
    );
}

function Section({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) {
    return (
        <section className="border-b border-line p-4">
            <div className="mb-3 flex items-center justify-between">
                <h3 className="text-[11px] font-semibold tracking-wide text-faint uppercase">{title}</h3>
                {action}
            </div>
            {children}
        </section>
    );
}

function NodeInspector({
    node,
    agents,
    used,
    meta,
    operators,
    readOnly,
    problem,
    onChange,
    onDelete,
}: {
    node: FlowRfNode;
    agents: AgentRef[];
    used: Set<string>;
    meta: Omit<GraphData, 'nodes' | 'edges'>;
    operators: string[];
    readOnly: boolean;
    problem: string | null;
    onChange: (patch: Record<string, unknown>) => void;
    onDelete: () => void;
}) {
    const { tenant } = usePage().props;
    const kind = node.data.kind;
    const data = node.data.data;
    const info = NODE_META[kind];
    const Icon = info.icon;
    const agent = node.data.agent;
    const conditionFields = [...CONDITION_FIELDS, ...meta.fields.map((f) => ({ value: `dados.${f.key}`, label: `Dado: ${f.label}` }))];

    return (
        <div>
            <div className="flex items-center gap-3 border-b border-line p-4">
                {agent ? (
                    <AgentAvatar shape={agent.shape} color={agent.color} size={40} />
                ) : (
                    <span className="flex size-10 items-center justify-center rounded-xl text-white" style={{ background: info.tint }}>
                        <Icon className="size-5" />
                    </span>
                )}
                <div className="min-w-0 flex-1">
                    <div className="truncate font-semibold">{node.data.title}</div>
                    <div className="text-xs text-muted">{info.hint}</div>
                </div>
                {!readOnly && kind !== 'gatilho' ? (
                    <IconButton label="Remover nó" onClick={onDelete}>
                        <Trash2 className="size-4" />
                    </IconButton>
                ) : null}
            </div>
            {problem ? (
                <div className="mx-4 mt-4 flex gap-2 rounded-2xl bg-warning/10 p-3 text-xs text-warning">
                    <AlertTriangle className="size-4 shrink-0" /> {problem}
                </div>
            ) : null}

            <fieldset disabled={readOnly} className="space-y-0">
                {kind !== 'agente' && kind !== 'gatilho' ? (
                    <Section title="Nome no quadro">
                        <Input value={(data.titulo as string) ?? ''} placeholder={info.label} onChange={(e) => onChange({ titulo: e.target.value })} />
                    </Section>
                ) : null}

                {kind === 'gatilho' ? (
                    <Section title="Início do turno">
                        <Switch
                            checked={data.retomar_responsavel !== false}
                            onChange={(v) => onChange({ retomar_responsavel: v })}
                            label="Retomar no agente responsável"
                        />
                        <p className="mt-2 text-xs text-muted">
                            Ligado: a partir do segundo turno, a conversa continua no último agente que respondeu (quem recebeu a vez), sem passar de novo pelo começo.
                        </p>
                    </Section>
                ) : null}

                {kind === 'agente' ? (
                    <Section title="Agente">
                        <Select value={(data.agent_id as string) ?? ''} onChange={(e) => onChange({ agent_id: e.target.value })}>
                            <option value="">Escolha…</option>
                            {agents.map((a) => (
                                <option key={a.id} value={a.id} disabled={used.has(a.id) && a.id !== data.agent_id}>
                                    {a.name} (@{a.key}){a.published ? '' : ' — não publicado'}
                                </option>
                            ))}
                        </Select>
                        {agent ? (
                            <div className="mt-3 space-y-1 text-xs text-muted">
                                <div>Modelo: {agent.modelLabel ?? '—'}</div>
                                <div>Ferramentas: {agent.tools && agent.tools.length > 0 ? agent.tools.join(', ') : 'nenhuma'}</div>
                                <Link href={`/painel/${tenant?.slug}/agentes/${agent.id}`} className="inline-block pt-1 text-accent hover:underline">
                                    Abrir o agente
                                </Link>
                            </div>
                        ) : null}
                        <p className="mt-3 text-xs text-muted">
                            O agente sempre classifica a etapa do cliente. Ligue a alça azul a outro agente para permitir passar a vez, e a roxa para permitir consultá-lo. A saída vermelha é seguida quando o agente falha.
                        </p>
                    </Section>
                ) : null}

                {kind === 'condicao' ? (
                    <RulesEditor rules={rules(data)} fields={conditionFields} operators={operators} stages={meta.stages} onChange={(r) => onChange({ regras: r })} />
                ) : null}

                {kind === 'transformar' ? (
                    <>
                        <AssignmentsEditor
                            value={Array.isArray(data.atribuicoes) ? (data.atribuicoes as { campo: string; valor: string }[]) : []}
                            fields={meta.fields}
                            stages={meta.stages}
                            onChange={(v) => onChange({ atribuicoes: v })}
                        />
                        <label className="flex items-start gap-2 px-1 text-sm">
                            <input type="checkbox" className="mt-1" checked={data.substituir_mensagens === true} onChange={(e) => onChange({ substituir_mensagens: e.target.checked })} />
                            <span>
                                Substituir as mensagens do agente
                                <span className="block text-xs text-muted">As mensagens deste nó vão no lugar da resposta que o agente escreveu (ex.: mensagem final fixa do roteiro).</span>
                            </span>
                        </label>
                    </>
                ) : null}

                {kind === 'midia' ? <MediaEditor data={data} fields={meta.fields} onChange={onChange} /> : null}

                {kind === 'conhecimento' ? (
                    <Section title="Busca">
                        <Field label="Categorias" hint="Separadas por vírgula. Vazio = todas as aprovadas.">
                            <Input
                                value={Array.isArray(data.categorias) ? (data.categorias as string[]).join(', ') : ''}
                                onChange={(e) => onChange({ categorias: e.target.value.split(',').map((s) => s.trim()).filter(Boolean) })}
                            />
                        </Field>
                        <p className="mt-2 text-xs text-muted">Os trechos encontrados para a mensagem do cliente entram no contexto dos agentes seguintes.</p>
                    </Section>
                ) : null}

                {kind === 'validador' ? (
                    <Section title="Validação">
                        <Field label="Reescritas permitidas" hint="Quantas vezes o agente pode reescrever antes de seguir pela saída de erro.">
                            <Input type="number" min={0} max={3} value={Number(data.tentativas ?? 1)} onChange={(e) => onChange({ tentativas: Number(e.target.value) })} />
                        </Field>
                        <div className="mt-3">
                            <Switch
                                checked={data.permite_pedir_documentos !== false}
                                onChange={(v) => onChange({ permite_pedir_documentos: v })}
                                label="Agentes podem pedir documentos"
                            />
                        </div>
                        <p className="mt-2 text-xs text-muted">Usa as regras de saída do tenant: dados pessoais, vazamento do prompt, termos proibidos e menções a ferramentas internas.</p>
                    </Section>
                ) : null}

                {kind === 'bitrix' ? (
                    <Section title="Bitrix24">
                        <p className="text-xs text-muted">
                            Envia o cliente uma vez só: contato, deal, fatura, documento e aviso à equipe. Roda depois da resposta, sem fazer o cliente esperar. Simulador e
                            reexecuções de teste nunca enviam.
                        </p>
                        <Link href={`/painel/${tenant?.slug}/configuracoes/bitrix`} className="mt-2 inline-block text-xs text-accent hover:underline">
                            Configurar o webhook e ver os envios
                        </Link>
                    </Section>
                ) : null}

                {kind === 'resposta' ? (
                    <Section title="Resposta">
                        <Field label="Texto padrão" hint="Enviado quando nenhum agente redigiu mensagens (ex.: saída de erro).">
                            <Textarea rows={3} value={(data.texto_padrao as string) ?? ''} onChange={(e) => onChange({ texto_padrao: e.target.value })} />
                        </Field>
                    </Section>
                ) : null}
            </fieldset>
        </div>
    );
}

function RulesEditor({
    rules: list,
    fields,
    operators,
    stages,
    onChange,
}: {
    rules: Rule[];
    fields: { value: string; label: string }[];
    operators: string[];
    stages: Stage[];
    onChange: (r: Rule[]) => void;
}) {
    const set = (i: number, patch: Partial<Rule>) => onChange(list.map((r, j) => (j === i ? { ...r, ...patch } : r)));
    return (
        <Section
            title="Regras (a primeira verdadeira vence)"
            action={
                <button type="button" className="text-xs text-accent" onClick={() => onChange([...list, { id: uid('r'), campo: 'etapa', operador: 'igual', valor: '' }])}>
                    <Plus className="inline size-3" /> Regra
                </button>
            }
        >
            <div className="space-y-3">
                {list.map((rule, i) => (
                    <div key={rule.id} className="space-y-2 rounded-2xl border border-line p-3">
                        <div className="flex gap-2">
                            <Select value={rule.campo} onChange={(e) => set(i, { campo: e.target.value })}>
                                {fields.map((f) => (
                                    <option key={f.value} value={f.value}>
                                        {f.label}
                                    </option>
                                ))}
                            </Select>
                            <IconButton label="Remover regra" onClick={() => onChange(list.filter((_, j) => j !== i))}>
                                <X className="size-4" />
                            </IconButton>
                        </div>
                        <Select value={rule.operador} onChange={(e) => set(i, { operador: e.target.value })}>
                            {operators.map((op) => (
                                <option key={op} value={op}>
                                    {OPERATOR_LABEL[op] ?? op}
                                </option>
                            ))}
                        </Select>
                        {rule.operador !== 'existe' && rule.operador !== 'nao_existe' ? (
                            rule.campo === 'etapa' ? (
                                <Select value={rule.valor ?? ''} onChange={(e) => set(i, { valor: e.target.value })}>
                                    <option value="">Escolha a etapa…</option>
                                    {stages.map((s) => (
                                        <option key={s.key} value={s.key}>
                                            {s.label}
                                        </option>
                                    ))}
                                </Select>
                            ) : (
                                <Input value={rule.valor ?? ''} placeholder="valor" onChange={(e) => set(i, { valor: e.target.value })} />
                            )
                        ) : null}
                    </div>
                ))}
            </div>
            <p className="mt-3 text-xs text-muted">Cada regra vira uma saída do nó; nenhuma verdadeira segue por “senão”.</p>
        </Section>
    );
}

function AssignmentsEditor({
    value,
    fields,
    stages,
    onChange,
}: {
    value: { campo: string; valor: string }[];
    fields: FieldDef[];
    stages: Stage[];
    onChange: (v: { campo: string; valor: string }[]) => void;
}) {
    const targets = [
        { value: 'mensagem', label: 'Mensagem ao cliente' },
        { value: 'imagem', label: 'Imagem ao cliente' },
        { value: 'etapa', label: 'Etapa' },
        { value: 'nota', label: 'Nota para os agentes' },
        ...fields.map((f) => ({ value: `dados.${f.key}`, label: `Dado: ${f.label}` })),
    ];
    const set = (i: number, patch: Partial<{ campo: string; valor: string }>) => onChange(value.map((v, j) => (j === i ? { ...v, ...patch } : v)));
    return (
        <Section
            title="Atribuições"
            action={
                <button type="button" className="text-xs text-accent" onClick={() => onChange([...value, { campo: 'mensagem', valor: '' }])}>
                    <Plus className="inline size-3" /> Atribuição
                </button>
            }
        >
            <div className="space-y-3">
                {value.map((item, i) => (
                    <div key={i} className="space-y-2 rounded-2xl border border-line p-3">
                        <div className="flex gap-2">
                            <Select value={item.campo} onChange={(e) => set(i, { campo: e.target.value })}>
                                {targets.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </Select>
                            <IconButton label="Remover" onClick={() => onChange(value.filter((_, j) => j !== i))}>
                                <X className="size-4" />
                            </IconButton>
                        </div>
                        {item.campo === 'imagem' ? (
                            <ImageField value={item.valor} onChange={(v) => set(i, { valor: v })} />
                        ) : item.campo === 'etapa' ? (
                            <Select value={item.valor} onChange={(e) => set(i, { valor: e.target.value })}>
                                <option value="">Escolha a etapa…</option>
                                {stages.map((s) => (
                                    <option key={s.key} value={s.key}>
                                        {s.label}
                                    </option>
                                ))}
                            </Select>
                        ) : (
                            <Textarea rows={2} value={item.valor} onChange={(e) => set(i, { valor: e.target.value })} />
                        )}
                    </div>
                ))}
            </div>
            <p className="mt-3 text-xs text-muted">
                Use <code>{'{{dados.campo}}'}</code> ou <code>{'{{etapa}}'}</code> para inserir valores.
            </p>
        </Section>
    );
}

/** Imagem enviada pelo fluxo ao cliente: sobe o arquivo e guarda a chave (D-143). */
function ImageField({ value, onChange }: { value: string; onChange: (v: string) => void }) {
    const { tenant } = usePage().props;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const upload = async (file: File) => {
        setBusy(true);
        setError(null);
        const form = new FormData();
        form.append('imagem', file);
        const res = await postForm<{ key?: string; message?: string }>(`/painel/${tenant!.slug}/fluxos/imagens`, form);
        setBusy(false);
        if (res.ok && res.data.key) {
            onChange(res.data.key);
        } else {
            setError(res.data.message ?? 'Não foi possível enviar a imagem.');
        }
    };
    return (
        <div className="space-y-2">
            {value ? <img src={`/painel/${tenant!.slug}/fluxos/imagens/${value}`} alt="Imagem do fluxo" className="max-h-48 rounded-xl border border-line" /> : null}
            <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-accent">
                {busy ? <Loader2 className="size-3.5 animate-spin" /> : <Plus className="size-3.5" />}
                {value ? 'Trocar imagem' : 'Enviar imagem (JPG, PNG ou WebP, até 5 MB)'}
                <input type="file" accept="image/jpeg,image/png,image/webp" className="hidden" disabled={busy} onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
            </label>
            {error ? <p className="text-xs text-danger">{error}</p> : null}
        </div>
    );
}

function MediaEditor({ data, fields, onChange }: { data: Record<string, unknown>; fields: FieldDef[]; onChange: (patch: Record<string, unknown>) => void }) {
    const map = (data.mapa && typeof data.mapa === 'object' ? data.mapa : {}) as Record<string, string>;
    const documentos = (data.documentos && typeof data.documentos === 'object' ? data.documentos : {}) as Record<string, unknown>;
    const custom = (Array.isArray(documentos.personalizados) ? documentos.personalizados : []) as CustomDoc[];
    const { personalizados: _omit, ...builtIn } = documentos;
    void _omit;
    const [docs, setDocs] = useState(() => JSON.stringify(builtIn, null, 2));
    const [docsError, setDocsError] = useState<string | null>(null);
    const entries = Object.entries(map);
    const setMap = (next: [string, string][]) => onChange({ mapa: Object.fromEntries(next.filter(([k]) => k !== '')) });

    return (
        <>
            <Section
                title="Campos lidos → dados do cliente"
                action={
                    <button type="button" className="text-xs text-accent" onClick={() => setMap([...entries, ['', fields[0]?.key ?? '']])}>
                        <Plus className="inline size-3" /> Ligação
                    </button>
                }
            >
                <div className="space-y-2">
                    {entries.map(([from, to], i) => (
                        <div key={i} className="flex items-center gap-2">
                            <Input value={from} placeholder="campo do documento" onChange={(e) => setMap(entries.map((x, j) => (j === i ? [e.target.value, x[1]] : x)))} />
                            <span className="text-faint">→</span>
                            <Select value={to} onChange={(e) => setMap(entries.map((x, j) => (j === i ? [x[0], e.target.value] : x)))}>
                                {fields.map((f) => (
                                    <option key={f.key} value={f.key}>
                                        {f.label}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    ))}
                </div>
                <p className="mt-2 text-xs text-muted">Campos com o mesmo nome de um dado do fluxo (ex.: cpf) são aplicados sem ligação. Fonte: documento.</p>
            </Section>
            <CustomDocsEditor docs={custom} onChange={(next) => onChange({ documentos: { ...documentos, personalizados: next } })} />
            <Section title="Fatura e identidade (avançado)">
                <Textarea
                    rows={8}
                    className="font-mono text-xs"
                    value={docs}
                    onChange={(e) => {
                        setDocs(e.target.value);
                        try {
                            onChange({ documentos: { ...JSON.parse(e.target.value || '{}'), personalizados: custom } });
                            setDocsError(null);
                        } catch {
                            setDocsError('JSON inválido');
                        }
                    }}
                />
                {docsError ? <p className="mt-1 text-xs text-danger">{docsError}</p> : null}
                <p className="mt-2 text-xs text-muted">Campos e obrigatórios dos dois documentos do núcleo (fatura de energia e identidade), em JSON.</p>
            </Section>
        </>
    );
}

interface CustomDocField {
    chave: string;
    descricao: string;
    tipo?: string;
    obrigatorio?: boolean;
}

interface CustomDoc {
    chave: string;
    nome: string;
    descricao: string;
    campos: CustomDocField[];
}

const DOC_FIELD_TYPES: [string, string][] = [
    ['texto', 'Texto'],
    ['nome', 'Nome'],
    ['numero', 'Número'],
    ['valor', 'Valor (R$)'],
    ['data', 'Data'],
    ['documento', 'CPF/CNPJ'],
    ['codigo', 'Código'],
];

/** Documentos que o nó Mídia reconhece e lê, além de fatura e identidade (D-123). */
function CustomDocsEditor({ docs, onChange }: { docs: CustomDoc[]; onChange: (next: CustomDoc[]) => void }) {
    const set = (i: number, patch: Partial<CustomDoc>) => onChange(docs.map((d, j) => (j === i ? { ...d, ...patch } : d)));
    const setField = (i: number, k: number, patch: Partial<CustomDocField>) => set(i, { campos: docs[i].campos.map((f, j) => (j === k ? { ...f, ...patch } : f)) });
    return (
        <Section
            title="Documentos que a análise reconhece"
            action={
                <button
                    type="button"
                    className="text-xs text-accent"
                    onClick={() => onChange([...docs, { chave: '', nome: '', descricao: '', campos: [{ chave: '', descricao: '', tipo: 'texto', obrigatorio: false }] }])}
                >
                    <Plus className="inline size-3" /> Documento
                </button>
            }
        >
            <p className="mb-3 text-xs text-muted">
                Fatura de energia e identidade já vêm prontos. Cadastre outros (comprovante de residência, contrato, boleto…): a análise reconhece o documento pela descrição e lê
                os campos. Campos com o mesmo nome de um dado do fluxo são aplicados direto.
            </p>
            <div className="space-y-3">
                {docs.map((doc, i) => (
                    <div key={i} className="space-y-2 rounded-2xl border border-line p-3">
                        <div className="flex items-center gap-2">
                            <Input
                                value={doc.nome}
                                placeholder="Nome (ex.: Comprovante de residência)"
                                onChange={(e) => set(i, { nome: e.target.value, chave: doc.chave === '' || doc.chave === slug(doc.nome) ? slug(e.target.value) : doc.chave })}
                            />
                            <IconButton label="Remover documento" onClick={() => onChange(docs.filter((_, j) => j !== i))}>
                                <Trash2 className="size-4" />
                            </IconButton>
                        </div>
                        <Input
                            value={doc.chave}
                            placeholder="chave (ex.: comprovante_residencia)"
                            className="font-mono text-xs"
                            onChange={(e) => set(i, { chave: e.target.value })}
                        />
                        <Textarea
                            rows={2}
                            value={doc.descricao}
                            placeholder="Como reconhecer (ex.: conta de água, luz, gás ou telefone com nome e endereço do cliente)"
                            onChange={(e) => set(i, { descricao: e.target.value })}
                        />
                        <div className="space-y-1.5">
                            {doc.campos.map((f, k) => (
                                <div key={k} className="flex items-center gap-1.5">
                                    <Input className="w-32 font-mono text-xs" value={f.chave} placeholder="campo" onChange={(e) => setField(i, k, { chave: e.target.value })} />
                                    <Input className="flex-1 text-xs" value={f.descricao} placeholder="o que ler" onChange={(e) => setField(i, k, { descricao: e.target.value })} />
                                    <Select className="w-28 text-xs" value={f.tipo ?? 'texto'} onChange={(e) => setField(i, k, { tipo: e.target.value })}>
                                        {DOC_FIELD_TYPES.map(([v, l]) => (
                                            <option key={v} value={v}>
                                                {l}
                                            </option>
                                        ))}
                                    </Select>
                                    <label className="flex items-center gap-1 text-[11px] text-muted" title="Obrigatório: sem ele, a análise aponta documento incompleto">
                                        <input type="checkbox" checked={!!f.obrigatorio} onChange={(e) => setField(i, k, { obrigatorio: e.target.checked })} />
                                        obrig.
                                    </label>
                                    <IconButton label="Remover campo" onClick={() => set(i, { campos: doc.campos.filter((_, j) => j !== k) })}>
                                        <Trash2 className="size-3.5" />
                                    </IconButton>
                                </div>
                            ))}
                            <button
                                type="button"
                                className="text-xs text-accent"
                                onClick={() => set(i, { campos: [...doc.campos, { chave: '', descricao: '', tipo: 'texto', obrigatorio: false }] })}
                            >
                                <Plus className="inline size-3" /> Campo
                            </button>
                        </div>
                    </div>
                ))}
            </div>
        </Section>
    );
}

function EdgeInspector({ edge, nodes, readOnly, onDelete }: { edge: Edge; nodes: FlowRfNode[]; readOnly: boolean; onDelete: () => void }) {
    const kind = (edge.data?.kind as keyof typeof EDGE_META) ?? 'fluxo';
    const from = nodes.find((n) => n.id === edge.source);
    const to = nodes.find((n) => n.id === edge.target);
    const text = {
        fluxo: 'Quando o nó de origem termina por esta saída, a execução segue para o destino.',
        transferencia: `${from?.data.title} pode passar a vez para ${to?.data.title}, com um resumo. O próximo turno começa em quem recebeu a vez.`,
        consulta: `${from?.data.title} pode consultar ${to?.data.title} como ferramenta (pergunta e resposta, sem passar a vez).`,
    }[kind];
    return (
        <Section title="Conexão" action={!readOnly ? <IconButton label="Remover conexão" onClick={onDelete}><Trash2 className="size-4" /></IconButton> : undefined}>
            <div className="mb-2 text-sm font-medium">
                {from?.data.title} → {to?.data.title}
            </div>
            <Badge tone={kind === 'fluxo' ? 'neutral' : 'accent'}>{EDGE_META[kind].label}{edge.sourceHandle === 'erro' ? ' (erro)' : ''}</Badge>
            <p className="mt-3 text-xs text-muted">{text}</p>
        </Section>
    );
}

function FlowSettings({
    meta,
    setMeta,
    parameters,
    fieldTypes,
    problems,
    readOnly,
    onFocus,
}: {
    meta: Omit<GraphData, 'nodes' | 'edges'>;
    setMeta: React.Dispatch<React.SetStateAction<Omit<GraphData, 'nodes' | 'edges'>>>;
    parameters: { key: string; default: unknown }[];
    fieldTypes: string[];
    problems: Problem[];
    readOnly: boolean;
    onFocus: (nodeId: string) => void;
}) {
    const [tab, setTab] = useState<'etapas' | 'dados' | 'limites' | 'problemas'>(problems.length > 0 ? 'problemas' : 'etapas');
    const setStage = (i: number, patch: Partial<Stage>) => setMeta((m) => ({ ...m, stages: m.stages.map((s, j) => (j === i ? { ...s, ...patch } : s)) }));
    const setField = (i: number, patch: Partial<FieldDef>) => setMeta((m) => ({ ...m, fields: m.fields.map((f, j) => (j === i ? { ...f, ...patch } : f)) }));

    return (
        <div>
            <div className="border-b border-line p-4">
                <Segmented
                    value={tab}
                    onChange={setTab}
                    options={[
                        { value: 'etapas', label: 'Etapas' },
                        { value: 'dados', label: 'Dados' },
                        { value: 'limites', label: 'Limites' },
                        { value: 'problemas', label: `Problemas${problems.length ? ` (${problems.length})` : ''}` },
                    ]}
                />
            </div>
            <fieldset disabled={readOnly}>
                {tab === 'etapas' ? (
                    <Section
                        title="Etapas do cliente"
                        action={
                            <button type="button" className="text-xs text-accent" onClick={() => setMeta((m) => ({ ...m, stages: [...m.stages, { key: `etapa_${m.stages.length + 1}`, label: 'Nova etapa', description: '', color: STAGE_COLORS[m.stages.length % STAGE_COLORS.length] }] }))}>
                                <Plus className="inline size-3" /> Etapa
                            </button>
                        }
                    >
                        <p className="mb-3 text-xs text-muted">Todo agente classifica a conversa em uma destas etapas, a cada resposta. A descrição orienta a classificação.</p>
                        <div className="space-y-3">
                            {meta.stages.map((s, i) => (
                                <div key={i} className="space-y-2 rounded-2xl border border-line p-3">
                                    <div className="flex items-center gap-2">
                                        <input type="color" value={s.color} onChange={(e) => setStage(i, { color: e.target.value })} className="size-7 shrink-0 cursor-pointer rounded-full border-0 bg-transparent" aria-label="Cor" />
                                        <Input value={s.label} onChange={(e) => setStage(i, { label: e.target.value })} onBlur={() => s.key.startsWith('etapa_') && setStage(i, { key: slug(s.label) || s.key })} />
                                        <IconButton label="Remover etapa" onClick={() => setMeta((m) => ({ ...m, stages: m.stages.filter((_, j) => j !== i) }))}>
                                            <X className="size-4" />
                                        </IconButton>
                                    </div>
                                    <div className="text-[11px] text-faint">chave: {s.key}</div>
                                    <Textarea rows={2} placeholder="Quando o cliente está nesta etapa?" value={s.description} onChange={(e) => setStage(i, { description: e.target.value })} />
                                </div>
                            ))}
                        </div>
                    </Section>
                ) : null}

                {tab === 'dados' ? (
                    <Section
                        title="Dados do cliente"
                        action={
                            <button type="button" className="text-xs text-accent" onClick={() => setMeta((m) => ({ ...m, fields: [...m.fields, { key: `campo_${m.fields.length + 1}`, label: 'Novo campo', type: 'texto', description: '', options: [], pii: false }] }))}>
                                <Plus className="inline size-3" /> Campo
                            </button>
                        }
                    >
                        <p className="mb-3 text-xs text-muted">Campos que os agentes podem preencher. Valores são validados pelo tipo; dados pessoais ficam mascarados no painel.</p>
                        <div className="space-y-3">
                            {meta.fields.map((f, i) => (
                                <div key={i} className="space-y-2 rounded-2xl border border-line p-3">
                                    <div className="flex items-center gap-2">
                                        <Input value={f.label} onChange={(e) => setField(i, { label: e.target.value })} onBlur={() => f.key.startsWith('campo_') && setField(i, { key: slug(f.label) || f.key })} />
                                        <IconButton label="Remover campo" onClick={() => setMeta((m) => ({ ...m, fields: m.fields.filter((_, j) => j !== i) }))}>
                                            <X className="size-4" />
                                        </IconButton>
                                    </div>
                                    <div className="text-[11px] text-faint">chave: {f.key}</div>
                                    <div className="flex gap-2">
                                        <Select value={f.type} onChange={(e) => setField(i, { type: e.target.value })}>
                                            {fieldTypes.map((t) => (
                                                <option key={t} value={t}>
                                                    {FIELD_TYPE_LABEL[t] ?? t}
                                                </option>
                                            ))}
                                        </Select>
                                        <Switch checked={f.pii} onChange={(v) => setField(i, { pii: v })} label="Pessoal" />
                                    </div>
                                    {f.type === 'opcao' ? (
                                        <Input placeholder="opções, separadas por vírgula" value={f.options.join(', ')} onChange={(e) => setField(i, { options: e.target.value.split(',').map((s) => s.trim()).filter(Boolean) })} />
                                    ) : null}
                                    <Textarea rows={2} placeholder="O que é este dado? (ajuda os agentes)" value={f.description} onChange={(e) => setField(i, { description: e.target.value })} />
                                </div>
                            ))}
                        </div>
                    </Section>
                ) : null}

                {tab === 'limites' ? (
                    <Section title="Parâmetros deste fluxo">
                        <p className="mb-3 text-xs text-muted">Deixe em branco para usar o padrão. Os limites protegem cada turno contra laços e custos inesperados.</p>
                        <div className="space-y-2">
                            {parameters
                                .filter((p) => typeof p.default === 'number' || typeof p.default === 'boolean')
                                .map((p) => (
                                    <label key={p.key} className="flex items-center gap-2 text-xs">
                                        <span className="min-w-0 flex-1 truncate font-mono text-muted" title={p.key}>
                                            {p.key}
                                        </span>
                                        <Input
                                            className="h-8 w-28 text-xs"
                                            placeholder={String(p.default)}
                                            value={meta.params[p.key] === undefined ? '' : String(meta.params[p.key])}
                                            onChange={(e) =>
                                                setMeta((m) => {
                                                    const params = { ...m.params };
                                                    if (e.target.value === '') delete params[p.key];
                                                    else params[p.key] = typeof p.default === 'boolean' ? e.target.value === 'true' : Number(e.target.value);
                                                    return { ...m, params };
                                                })
                                            }
                                        />
                                    </label>
                                ))}
                        </div>
                    </Section>
                ) : null}
            </fieldset>

            {tab === 'problemas' ? (
                <Section title="Antes de publicar">
                    {problems.length === 0 ? (
                        <p className="flex items-center gap-2 text-sm text-success">
                            <Check className="size-4" /> Nenhum problema. O fluxo pode ser publicado.
                        </p>
                    ) : (
                        <ul className="space-y-2">
                            {problems.map((p, i) => (
                                <li key={i}>
                                    <button
                                        type="button"
                                        disabled={!p.node}
                                        onClick={() => p.node && onFocus(p.node)}
                                        className="flex w-full gap-2 rounded-xl p-2 text-left text-xs text-warning enabled:hover:bg-surface-2"
                                    >
                                        <AlertTriangle className="size-4 shrink-0" /> {p.message}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            ) : null}
        </div>
    );
}

function PublishDialog({ open, onClose, url, problems }: { open: boolean; onClose: () => void; url: string; problems: Problem[] }) {
    const [notes, setNotes] = useState('');
    const [busy, setBusy] = useState(false);
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()} title="Publicar o fluxo" description="A versão publicada passa a valer no próximo turno das conversas (se o fluxo estiver ativo).">
            {problems.length > 0 ? (
                <div className="mb-4 rounded-2xl bg-warning/10 p-3 text-sm text-warning">Corrija os {problems.length} problema(s) indicados no painel à direita antes de publicar.</div>
            ) : null}
            <Field label="O que mudou?" hint="Opcional, aparece no histórico de versões.">
                <Textarea rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} />
            </Field>
            <div className="mt-5 flex justify-end gap-2">
                <Button variant="ghost" onClick={onClose}>
                    Cancelar
                </Button>
                <Button
                    disabled={problems.length > 0 || busy}
                    onClick={() => {
                        setBusy(true);
                        router.post(`${url}/publicar`, { notes }, { onFinish: () => { setBusy(false); onClose(); } });
                    }}
                >
                    <Rocket className="size-4" /> Publicar
                </Button>
            </div>
        </Dialog>
    );
}
