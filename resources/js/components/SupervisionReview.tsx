import { Link, usePage } from '@inertiajs/react';
import { AlertTriangle, MessageSquareWarning, Send } from 'lucide-react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { Badge } from '@/components/ui';
import { cn } from '@/lib/cn';
import { dateTime, ms, usd } from '@/lib/format';

export interface ReviewAgent {
    id: string;
    key: string;
    name: string;
    role: string;
    shape: AgentShape;
    color: string;
}

export interface Review {
    id: string;
    status: 'ok' | 'falhou';
    verdict: 'ok' | 'ajustar' | 'grave' | null;
    score: number | null;
    summary: string | null;
    correction: string[] | null;
    correctionStatus: 'nenhuma' | 'enviada' | 'desligada' | 'atrasada';
    error: string | null;
    executionId: string | null;
    /** Revisão de uma conversa de teste (modo local): o agente testado. */
    testAgentId: string | null;
    modelLabel: string | null;
    costMicros: number | null;
    latencyMs: number | null;
    createdAt: string;
    supervisor: ReviewAgent;
    feedbacks: { id: string; kind: 'bronca' | 'sugestao' | 'elogio'; text: string; active: boolean; agent: ReviewAgent }[];
}

export const VERDICT: Record<string, { label: string; tone: 'success' | 'warning' | 'danger' }> = {
    ok: { label: 'Tudo certo', tone: 'success' },
    ajustar: { label: 'Ajustar', tone: 'warning' },
    grave: { label: 'Grave', tone: 'danger' },
};

const FEEDBACK: Record<string, { label: string; tone: 'danger' | 'accent' | 'success' }> = {
    bronca: { label: 'bronca', tone: 'danger' },
    sugestao: { label: 'sugestão', tone: 'accent' },
    elogio: { label: 'elogio', tone: 'success' },
};

const CORRECTION: Record<Review['correctionStatus'], string> = {
    nenhuma: '',
    enviada: 'Correção enviada ao cliente',
    desligada: 'Correção sugerida (o supervisor não tem permissão para falar com o cliente)',
    atrasada: 'Correção não enviada: a conversa já tinha seguido',
};

/** Uma revisão no estilo de chat: o supervisor fala, menciona cada agente e mostra a correção. */
export function SupervisionReviewCard({ review, showExecution = true }: { review: Review; showExecution?: boolean }) {
    const { tenant } = usePage().props;
    const verdict = review.verdict ? VERDICT[review.verdict] : null;

    return (
        <article className="flex gap-3">
            <AgentAvatar shape={review.supervisor.shape} color={review.supervisor.color} size={36} />
            <div className="min-w-0 flex-1">
                <header className="flex flex-wrap items-center gap-2 text-xs text-muted">
                    <span className="text-sm font-semibold text-fg">{review.supervisor.name}</span>
                    {verdict ? <Badge tone={verdict.tone}>{verdict.label}</Badge> : null}
                    {review.score !== null ? <span className="font-medium">nota {review.score}/10</span> : null}
                    <span>· {dateTime(review.createdAt)}</span>
                    <span className="flex-1" />
                    {review.modelLabel ? (
                        <span className="text-faint">
                            {review.modelLabel}
                            {review.latencyMs ? ` · ${ms(review.latencyMs)}` : ''}
                            {review.costMicros !== null ? ` · ${usd(review.costMicros)}` : ''}
                        </span>
                    ) : null}
                    {showExecution && review.executionId ? (
                        <Link href={`/painel/${tenant!.slug}/execucoes/${review.executionId}`} className="text-accent hover:underline">
                            ver atendimento
                        </Link>
                    ) : null}
                    {showExecution && review.testAgentId ? (
                        <Link href={`/painel/${tenant!.slug}/agentes/${review.testAgentId}`} className="text-accent hover:underline">
                            conversa de teste
                        </Link>
                    ) : null}
                </header>

                {review.status === 'falhou' ? (
                    <p className="mt-2 flex items-start gap-2 rounded-2xl bg-danger/10 px-3.5 py-2.5 text-sm text-danger">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" /> A revisão falhou: {review.error}
                    </p>
                ) : (
                    <div className="mt-2 space-y-2">
                        {review.summary ? <div className="rounded-3xl rounded-tl-lg bg-bubble px-4 py-2.5 text-sm whitespace-pre-wrap">{review.summary}</div> : null}
                        {review.feedbacks.map((f) => (
                            <div key={f.id} className="rounded-3xl rounded-tl-lg bg-bubble px-4 py-2.5 text-sm">
                                <span className="mr-1.5 inline-flex items-center gap-1.5 align-middle">
                                    <AgentAvatar shape={f.agent.shape} color={f.agent.color} size={16} />
                                    <span className="font-semibold text-accent">@{f.agent.name}</span>
                                    <Badge tone={FEEDBACK[f.kind].tone}>{FEEDBACK[f.kind].label}</Badge>
                                </span>
                                <span className="whitespace-pre-wrap">{f.text}</span>
                                {!f.active && f.kind !== 'elogio' ? <span className="ml-2 text-xs text-faint">(arquivado)</span> : null}
                            </div>
                        ))}
                        {review.correction && review.correction.length > 0 ? (
                            <div
                                className={cn(
                                    'rounded-2xl border px-4 py-3 text-sm',
                                    review.correctionStatus === 'enviada' ? 'border-success/40 bg-success/5' : 'border-dashed border-line',
                                )}
                            >
                                <p className="mb-1.5 flex items-center gap-1.5 text-xs font-medium text-muted">
                                    {review.correctionStatus === 'enviada' ? <Send className="size-3.5 text-success" /> : <MessageSquareWarning className="size-3.5" />}
                                    {CORRECTION[review.correctionStatus] || 'Correção sugerida'}
                                </p>
                                {review.correction.map((m, i) => (
                                    <p key={i} className="whitespace-pre-wrap">
                                        {m}
                                    </p>
                                ))}
                            </div>
                        ) : null}
                    </div>
                )}
            </div>
        </article>
    );
}
