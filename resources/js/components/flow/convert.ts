import { type Edge, MarkerType } from '@xyflow/react';
import type { FlowRfNode, NodeRunState } from '@/components/flow/FlowNode';
import { type AgentRef, EDGE_META, type EdgeType, type GraphData, type GraphEdge, type GraphNode, nodeTitle } from '@/lib/graph';

export interface ToRfOptions {
    problems?: Record<string, string>;
    run?: Record<string, NodeRunState>;
    order?: Record<string, number[]>;
    /** Conexões percorridas na execução (source→target). */
    walked?: Set<string>;
    readOnly?: boolean;
}

export function toRfNodes(graph: GraphData, agents: AgentRef[], opts: ToRfOptions = {}): FlowRfNode[] {
    return graph.nodes.map((node) => toRfNode(node, agents, opts));
}

export function toRfNode(node: GraphNode, agents: AgentRef[], opts: ToRfOptions = {}): FlowRfNode {
    return {
        id: node.id,
        type: 'graph',
        position: node.position,
        deletable: node.type !== 'gatilho' && !opts.readOnly,
        data: {
            kind: node.type,
            data: node.data,
            title: nodeTitle(node, agents),
            agent: node.type === 'agente' ? (agents.find((a) => a.id === node.data.agent_id) ?? null) : null,
            problem: opts.problems?.[node.id] ?? null,
            run: opts.run?.[node.id] ?? null,
            order: opts.order?.[node.id] ?? [],
            readOnly: opts.readOnly ?? false,
        },
    };
}

export function toRfEdges(graph: GraphData, opts: ToRfOptions = {}): Edge[] {
    return graph.edges.map((edge) => toRfEdge(edge, opts));
}

export function toRfEdge(edge: GraphEdge, opts: ToRfOptions = {}): Edge {
    const meta = EDGE_META[edge.type];
    const walked = opts.walked?.has(`${edge.source}>${edge.target}`) ?? false;
    const isError = edge.sourceHandle === 'erro';
    const color = isError ? 'var(--danger)' : meta.color;
    return {
        id: edge.id,
        source: edge.source,
        target: edge.target,
        sourceHandle: edge.type === 'fluxo' ? edge.sourceHandle : edge.type,
        targetHandle: edge.type === 'fluxo' ? null : 'in-agente',
        type: edge.type === 'fluxo' ? 'smoothstep' : 'default',
        animated: walked || edge.type === 'consulta',
        label: edge.type !== 'fluxo' ? meta.label : isError ? 'erro' : undefined,
        labelStyle: { fontSize: 11, fill: 'var(--muted)' },
        labelBgStyle: { fill: 'var(--surface)' },
        markerEnd: { type: MarkerType.ArrowClosed, color, width: 16, height: 16 },
        style: {
            stroke: color,
            strokeWidth: walked ? 3 : 1.6,
            strokeDasharray: meta.dashed || isError ? '6 4' : undefined,
            opacity: opts.walked && !walked ? 0.35 : 1,
        },
        data: { kind: edge.type },
    };
}

export function edgeKindFromHandle(handle: string | null | undefined): EdgeType {
    return handle === 'transferencia' ? 'transferencia' : handle === 'consulta' ? 'consulta' : 'fluxo';
}

/** Volta do React Flow para o formato salvo. */
export function fromRf(nodes: FlowRfNode[], edges: Edge[], base: GraphData): GraphData {
    return {
        ...base,
        nodes: nodes.map((n) => ({
            id: n.id,
            type: n.data.kind,
            position: { x: Math.round(n.position.x), y: Math.round(n.position.y) },
            data: n.data.data,
        })),
        edges: edges.map((e) => {
            const kind = (e.data?.kind as EdgeType | undefined) ?? edgeKindFromHandle(e.sourceHandle);
            return {
                id: e.id,
                source: e.source,
                target: e.target,
                sourceHandle: kind === 'fluxo' ? (e.sourceHandle ?? 'saida') : 'saida',
                type: kind,
            };
        }),
    };
}
