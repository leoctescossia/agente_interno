import { usd } from '@/lib/format';

/** Custo de uma resposta ou da conversa inteira, com a divisão (micro-USD). */
export interface Cost {
    total: number;
    agente: number;
    supervisao: number;
    arquivos: number;
    outros: number;
    /** Chamadas sem preço cadastrado: o valor real é maior. */
    semPreco: number;
    mensagens?: number;
}

export interface ConversationCost extends Cost {
    /** Pelo id da última mensagem de cada resposta. */
    byMessage: Record<string, Cost>;
}

export function costParts(cost: Cost): string {
    return [
        ['agente', cost.agente] as const,
        ['supervisão', cost.supervisao] as const,
        ['leitura de arquivos', cost.arquivos] as const,
        ['outros', cost.outros] as const,
    ]
        .filter(([, value]) => value > 0)
        .map(([label, value]) => `${label} ${usd(value)}`)
        .join(' · ');
}

const missing = (cost: Cost) => (cost.semPreco > 0 ? ` (falta o preço de ${cost.semPreco} ${cost.semPreco > 1 ? 'chamadas' : 'chamada'})` : '');

/** Linha abaixo da resposta do agente; `compact` deixa a divisão só ao passar o mouse. */
export function MessageCost({ cost, compact = false }: { cost?: Cost; compact?: boolean }) {
    if (!cost) return null;
    const parts = costParts(cost);
    return (
        <span className="px-2 text-[11px] text-faint" title={parts || undefined}>
            {(cost.mensagens ?? 1) > 1 ? `Custo das ${cost.mensagens} mensagens: ` : 'Custo: '}
            <b className="font-medium text-muted">{usd(cost.total)}</b>
            {parts && !compact ? ` (${parts})` : ''}
            {missing(cost)}
        </span>
    );
}

/** Total da conversa, com a divisão ao passar o mouse. */
export function ConversationCostTotal({ cost }: { cost?: Cost | null }) {
    if (!cost) return null;
    return (
        <span title={costParts(cost) || undefined} className="whitespace-nowrap">
            Custo da conversa: <b className="font-medium text-fg">{usd(cost.total)}</b>
            {missing(cost)}
        </span>
    );
}
