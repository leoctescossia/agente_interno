import { Link, usePage } from '@inertiajs/react';
import { AlertTriangle, MessageSquareWarning, Send } from 'lucide-react';
import { useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { Badge, Button, Input, Select, Textarea } from '@/components/ui';
import { cn } from '@/lib/cn';
import { dateTime, ms, usd } from '@/lib/format';
import { sendJson } from '@/lib/http';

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
    /** Tipo dos erros apontados (D-151). */
    errorTypes?: string[];
    correction: string[] | null;
    correctionStatus: 'nenhuma' | 'enviada' | 'desligada' | 'atrasada' | 'substituida';
    /** Revisão antes do envio: a resposta do agente que foi trocada (não chegou ao cliente). */
    originalReply?: string[] | null;
    /** Quem do painel editou a avaliação (D-141). */
    editedBy?: string | null;
    error: string | null;
    executionId: string | null;
    /** Revisão de uma conversa de teste (modo local): o agente testado. */
    testAgentId: string | null;
    modelLabel: string | null;
    costMicros: number | null;
    latencyMs: number | null;
    createdAt: string;
    supervisor: ReviewAgent;
    feedbacks: ReviewFeedback[];
}

export interface ReviewFeedback {
    id: string;
    kind: 'bronca' | 'sugestao' | 'elogio';
    text: string;
    active: boolean;
    editedBy?: string | null;
    agent: ReviewAgent;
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
    atrasada: 'Correção não enviada (chegaria fora de hora, depois da resposta)',
    substituida: 'Resposta corrigida antes do envio: o cliente recebeu esta no lugar da do agente',
};

/** Uma revisão no estilo de chat: o supervisor fala, menciona cada agente e mostra a correção. */
/**
 * Edição de um retorno do supervisor por um admin (D-141): texto e tipo. Usado no cartão da revisão
 * e na aba Retornos do agente.
 */
export function FeedbackEditForm({
    id,
    kind,
    text,
    onSaved,
    onCancel,
}: {
    id: string;
    kind: ReviewFeedback['kind'];
    text: string;
    onSaved: (f: { kind: ReviewFeedback['kind']; text: string; active: boolean; editedBy: string }) => void;
    onCancel: () => void;
}) {
    const { tenant } = usePage().props;
    const [draft, setDraft] = useState({ kind, text });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const save = async () => {
        setBusy(true);
        setError(null);
        const res = await sendJson<{ feedback?: { kind: ReviewFeedback['kind']; text: string; active: boolean; editedBy: string }; message?: string }>(
            'PATCH',
            `/painel/${tenant!.slug}/supervisao/retornos/${id}`,
            draft,
        );
        setBusy(false);
        if (res.ok && res.data.feedback) {
            onSaved(res.data.feedback);
        } else {
            setError(res.data.message ?? 'Não foi possível salvar.');
        }
    };
    return (
        <div className="mt-2 space-y-2">
            <Select value={draft.kind} onChange={(e) => setDraft({ ...draft, kind: e.target.value as ReviewFeedback['kind'] })} className="w-40">
                <option value="bronca">Bronca</option>
                <option value="sugestao">Sugestão</option>
                <option value="elogio">Elogio</option>
            </Select>
            <Textarea rows={4} value={draft.text} onChange={(e) => setDraft({ ...draft, text: e.target.value })} />
            {error ? <p className="text-xs text-danger">{error}</p> : null}
            <p className="text-xs text-muted">Broncas e sugestões ativas entram no contexto do agente; elogio não entra.</p>
            <div className="flex gap-2">
                <Button size="sm" onClick={save} disabled={busy || draft.text.trim() === ''}>
                    Salvar
                </Button>
                <Button size="sm" variant="ghost" onClick={onCancel} disabled={busy}>
                    Cancelar
                </Button>
            </div>
        </div>
    );
}

/** Um retorno dentro do cartão da revisão, com edição para admin. */
function FeedbackBubble({ feedback, canEdit }: { feedback: ReviewFeedback; canEdit: boolean }) {
    const [f, setF] = useState(feedback);
    const [editing, setEditing] = useState(false);
    return (
        <div className="rounded-3xl rounded-tl-lg bg-bubble px-4 py-2.5 text-sm">
            <span className="mr-1.5 inline-flex items-center gap-1.5 align-middle">
                <AgentAvatar shape={f.agent.shape} color={f.agent.color} size={16} />
                <span className="font-semibold text-accent">@{f.agent.name}</span>
                <Badge tone={FEEDBACK[f.kind].tone}>{FEEDBACK[f.kind].label}</Badge>
            </span>
            {editing ? (
                <FeedbackEditForm
                    id={f.id}
                    kind={f.kind}
                    text={f.text}
                    onCancel={() => setEditing(false)}
                    onSaved={(saved) => {
                        setF({ ...f, ...saved });
                        setEditing(false);
                    }}
                />
            ) : (
                <>
                    <span className="whitespace-pre-wrap">{f.text}</span>
                    {!f.active && f.kind !== 'elogio' ? <span className="ml-2 text-xs text-faint">(arquivado)</span> : null}
                    {f.editedBy ? <span className="ml-2 text-xs text-faint">(editado por {f.editedBy})</span> : null}
                    {canEdit ? (
                        <button type="button" className="ml-2 text-xs text-muted hover:text-fg" onClick={() => setEditing(true)}>
                            editar
                        </button>
                    ) : null}
                </>
            )}
        </div>
    );
}

export function SupervisionReviewCard({ review: initial, showExecution = true }: { review: Review; showExecution?: boolean }) {
    const { tenant, auth } = usePage().props;
    const canEdit = !!auth.user?.isAdmin;
    const [review, setReview] = useState(initial);
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState({ verdict: initial.verdict ?? 'ok', score: initial.score ?? 0, summary: initial.summary ?? '' });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const verdict = review.verdict ? VERDICT[review.verdict] : null;
    const save = async () => {
        setBusy(true);
        setError(null);
        const res = await sendJson<{ review?: Review; message?: string }>('PATCH', `/painel/${tenant!.slug}/supervisao/revisoes/${review.id}`, draft);
        setBusy(false);
        if (res.ok && res.data.review) {
            setReview({ ...review, verdict: res.data.review.verdict, score: res.data.review.score, summary: res.data.review.summary, editedBy: res.data.review.editedBy });
            setEditing(false);
        } else {
            setError(res.data.message ?? 'Não foi possível salvar.');
        }
    };

    return (
        <article className="flex gap-3">
            <AgentAvatar shape={review.supervisor.shape} color={review.supervisor.color} size={36} />
            <div className="min-w-0 flex-1">
                <header className="flex flex-wrap items-center gap-2 text-xs text-muted">
                    <span className="text-sm font-semibold text-fg">{review.supervisor.name}</span>
                    {verdict ? <Badge tone={verdict.tone}>{verdict.label}</Badge> : null}
                    {(review.errorTypes ?? []).map((t) => (
                        <Badge key={t}>{t}</Badge>
                    ))}
                    {review.score !== null ? <span className="font-medium">nota {review.score}/10</span> : null}
                    <span>· {dateTime(review.createdAt)}</span>
                    {review.editedBy ? <span className="text-faint">· editada por {review.editedBy}</span> : null}
                    {canEdit && review.status === 'ok' && !editing ? (
                        <button
                            type="button"
                            className="hover:text-fg"
                            onClick={() => {
                                setDraft({ verdict: review.verdict ?? 'ok', score: review.score ?? 0, summary: review.summary ?? '' });
                                setEditing(true);
                            }}
                        >
                            editar avaliação
                        </button>
                    ) : null}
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
                        {editing ? (
                            <div className="space-y-2 rounded-2xl border border-line p-3">
                                <div className="flex flex-wrap items-center gap-2 text-sm">
                                    <Select value={draft.verdict} onChange={(e) => setDraft({ ...draft, verdict: e.target.value as 'ok' | 'ajustar' | 'grave' })} className="w-40">
                                        <option value="ok">Tudo certo</option>
                                        <option value="ajustar">Ajustar</option>
                                        <option value="grave">Grave</option>
                                    </Select>
                                    <span className="text-muted">nota</span>
                                    <Input
                                        inputMode="numeric"
                                        className="w-16"
                                        value={draft.score}
                                        onChange={(e) => setDraft({ ...draft, score: Math.min(10, Number(e.target.value.replace(/\D/g, '')) || 0) })}
                                    />
                                    <span className="text-muted">/10</span>
                                </div>
                                <Textarea rows={3} value={draft.summary} onChange={(e) => setDraft({ ...draft, summary: e.target.value })} />
                                {error ? <p className="text-xs text-danger">{error}</p> : null}
                                <div className="flex gap-2">
                                    <Button size="sm" onClick={save} disabled={busy || draft.summary.trim() === ''}>
                                        Salvar
                                    </Button>
                                    <Button size="sm" variant="ghost" onClick={() => setEditing(false)} disabled={busy}>
                                        Cancelar
                                    </Button>
                                </div>
                            </div>
                        ) : review.summary ? (
                            <div className="rounded-3xl rounded-tl-lg bg-bubble px-4 py-2.5 text-sm whitespace-pre-wrap">{review.summary}</div>
                        ) : null}
                        {review.feedbacks.map((f) => (
                            <FeedbackBubble key={f.id} feedback={f} canEdit={canEdit} />
                        ))}
                        {review.correction && review.correction.length > 0 ? (
                            <div
                                className={cn(
                                    'rounded-2xl border px-4 py-3 text-sm',
                                    review.correctionStatus === 'enviada' || review.correctionStatus === 'substituida' ? 'border-success/40 bg-success/5' : 'border-dashed border-line',
                                )}
                            >
                                <p className="mb-1.5 flex items-center gap-1.5 text-xs font-medium text-muted">
                                    {review.correctionStatus === 'enviada' || review.correctionStatus === 'substituida' ? <Send className="size-3.5 text-success" /> : <MessageSquareWarning className="size-3.5" />}
                                    {CORRECTION[review.correctionStatus] || 'Correção sugerida'}
                                </p>
                                {review.correction.map((m, i) => (
                                    <p key={i} className="whitespace-pre-wrap">
                                        {m}
                                    </p>
                                ))}
                                {review.originalReply && review.originalReply.length > 0 ? (
                                    <div className="mt-2 border-t border-line pt-2 text-xs text-muted">
                                        <p className="mb-1 font-medium">Resposta do agente (não enviada):</p>
                                        {review.originalReply.map((m, i) => (
                                            <p key={i} className="whitespace-pre-wrap line-through">
                                                {m}
                                            </p>
                                        ))}
                                    </div>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                )}
            </div>
        </article>
    );
}
