import { Handle, type Node, type NodeProps, Position } from '@xyflow/react';
import { AlertTriangle, Loader2 } from 'lucide-react';
import { memo } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { cn } from '@/lib/cn';
import { type AgentRef, NODE_META, type NodeType, OPERATOR_LABEL, type Rule, rules } from '@/lib/graph';

/** Estado visual de um nó numa execução (tela Execuções) ou problema no editor. */
export type NodeRunState = 'running' | 'ok' | 'erro' | null;

export type FlowNodeData = {
    kind: NodeType;
    data: Record<string, unknown>;
    title: string;
    agent: AgentRef | null;
    problem: string | null;
    run: NodeRunState;
    /** Ordem em que o nó foi visitado na execução (1, 2…). */
    order: number[];
    /** Quantos passos de raciocínio estão sendo transmitidos. */
    readOnly: boolean;
};

export type FlowRfNode = Node<FlowNodeData, 'graph'>;

const handleBase = '!size-3 !border-2 !border-surface';

function FlowNodeImpl({ data, selected }: NodeProps<FlowRfNode>) {
    const meta = NODE_META[data.kind];
    const Icon = meta.icon;
    const conditionRules: Rule[] = data.kind === 'condicao' ? rules(data.data) : [];

    return (
        <div
            className={cn(
                'group relative w-[248px] rounded-2xl border bg-surface shadow-soft transition',
                selected ? 'border-accent ring-4 ring-[var(--ring)]' : 'border-line',
                data.run === 'running' && 'border-accent',
                data.run === 'ok' && 'border-success',
                data.run === 'erro' && 'border-danger',
                data.problem && !data.readOnly && 'border-warning',
            )}
        >
            {data.kind !== 'gatilho' ? <Handle type="target" position={Position.Left} className={cn(handleBase, '!bg-faint')} /> : null}

            <div className="flex items-center gap-3 p-3">
                {data.kind === 'agente' && data.agent ? (
                    <AgentAvatar shape={data.agent.shape} color={data.agent.color} size={40} active={data.run === 'running'} />
                ) : (
                    <span className="flex size-10 shrink-0 items-center justify-center rounded-xl text-white" style={{ background: meta.tint }}>
                        <Icon className="size-5" />
                    </span>
                )}
                <div className="min-w-0 flex-1">
                    <div className="truncate text-sm font-semibold">{data.title}</div>
                    <div className="truncate text-xs text-muted">
                        {data.kind === 'agente' && data.agent ? `@${data.agent.key}${data.agent.modelLabel ? ` · ${data.agent.modelLabel}` : ''}` : meta.label}
                    </div>
                </div>
                {data.run === 'running' ? <Loader2 className="size-4 animate-spin text-accent" /> : null}
                {data.order.length > 0 ? (
                    <span className="rounded-full bg-surface-3 px-1.5 text-[10px] font-semibold text-muted">{data.order.join(' · ')}</span>
                ) : null}
            </div>

            {data.kind === 'agente' && data.agent?.role ? <p className="line-clamp-2 px-3 pb-3 text-xs text-muted">{data.agent.role}</p> : null}

            {data.kind === 'condicao' ? (
                <div className="space-y-1 border-t border-line px-3 py-2">
                    {conditionRules.map((rule) => (
                        <div key={rule.id} className="relative pr-2 text-right text-[11px] text-muted">
                            <span className="truncate">
                                {rule.campo} {OPERATOR_LABEL[rule.operador] ?? rule.operador} {rule.valor ?? ''}
                            </span>
                            <Handle id={rule.id} type="source" position={Position.Right} className={cn(handleBase, '!-right-[15px] !bg-[#8b5cf6]')} />
                        </div>
                    ))}
                    <div className="relative pr-2 text-right text-[11px] text-faint">
                        senão
                        <Handle id="senao" type="source" position={Position.Right} className={cn(handleBase, '!-right-[15px] !bg-faint')} />
                    </div>
                </div>
            ) : null}

            {data.problem && !data.readOnly ? (
                <div className="flex items-start gap-1.5 border-t border-line px-3 py-2 text-[11px] text-warning">
                    <AlertTriangle className="mt-px size-3 shrink-0" />
                    <span className="line-clamp-2">{data.problem}</span>
                </div>
            ) : null}

            {data.kind !== 'condicao' && data.kind !== 'resposta' ? (
                <Handle id="saida" type="source" position={Position.Right} className={cn(handleBase, '!bg-fg')} title="Saída" />
            ) : null}
            {meta.errorExit ? (
                <Handle
                    id="erro"
                    type="source"
                    position={Position.Right}
                    style={{ top: 'auto', bottom: 10 }}
                    className={cn(handleBase, '!bg-danger')}
                    title="Saída de erro"
                />
            ) : null}
            {data.kind === 'agente' ? (
                <>
                    <Handle
                        id="transferencia"
                        type="source"
                        position={Position.Bottom}
                        style={{ left: '35%' }}
                        className={cn(handleBase, '!bg-[#2f6df6]')}
                        title="Passar a vez para outro agente"
                    />
                    <Handle
                        id="consulta"
                        type="source"
                        position={Position.Bottom}
                        style={{ left: '65%' }}
                        className={cn(handleBase, '!bg-[#8b5cf6]')}
                        title="Consultar outro agente"
                    />
                    <Handle id="in-agente" type="target" position={Position.Top} className={cn(handleBase, '!bg-faint')} />
                </>
            ) : null}
        </div>
    );
}

export const FlowNode = memo(FlowNodeImpl);
export const nodeTypes = { graph: FlowNode };
