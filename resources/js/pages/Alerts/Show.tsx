import { Link, router, usePage } from '@inertiajs/react';
import { Loader2, RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { PageHeader } from '@/components/data';
import { type Proposal, ProposalCard } from '@/components/ProposalCard';
import type { ReviewAgent } from '@/components/SupervisionReview';
import { Badge, Button } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime, usd } from '@/lib/format';
import { sendJson } from '@/lib/http';

interface Case {
    id: string;
    types: string[];
    client: string[];
    reply: string[];
    /** O supervisor trocou a resposta antes do envio: o cliente recebeu `correction`. */
    replaced: boolean;
    correction: string[];
    summary: string | null;
    said: string | null;
    right: string | null;
    version: number | null;
    conversationId: string | null;
    at: string;
}

interface Props {
    alert: {
        id: string;
        text: string;
        at: string;
        closedAt: string | null;
        closedBy: string | null;
        status: 'analisando' | 'pronta' | 'falhou' | null;
        diagnosis: string | null;
        cause: string | null;
        error: string | null;
        supervisor: string | null;
        version: number | null;
        discarded: { titulo: string; motivo: string }[];
        modelLabel: string | null;
        costMicros: number | null;
    };
    agent: ReviewAgent;
    cases: Case[];
    proposals: Proposal[];
    canDecide: boolean;
}

export default function AlertShow({ alert, agent, cases, proposals, canDecide }: Props) {
    const { tenant, auth } = usePage().props;
    const base = `/painel/${tenant!.slug}`;
    const analyzing = alert.status === 'analisando';
    const pending = proposals.filter((p) => p.status === 'pendente').length;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);

    useEffect(() => {
        if (!analyzing) return;
        const timer = window.setInterval(() => !document.hidden && router.reload(), 4000);
        return () => window.clearInterval(timer);
    }, [analyzing]);

    const analyze = () => router.post(`${base}/alertas/${alert.id}/analisar`, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const dismiss = async () => {
        setBusy(true);
        const res = await sendJson('POST', `${base}/alertas/${alert.id}/visto`).catch(() => null);
        setBusy(false);
        setError(!res?.ok);
        if (res?.ok) router.reload();
    };

    return (
        <AppLayout title="Aviso de delírio" header={<PageHeader title={`Delírios de ${agent.name}`} subtitle={alert.text} />}>
            <div className="mx-auto max-w-4xl space-y-8 px-6 py-6">
                {alert.closedAt ? (
                    <p className="rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        {alert.closedBy === 'sistema' ? 'Aviso fechado pelo sistema: as respostas voltaram ao normal' : `Aviso fechado por ${alert.closedBy ?? 'uma pessoa'}`} em{' '}
                        {dateTime(alert.closedAt)}.
                    </p>
                ) : null}

                <section>
                    <h2 className="text-lg font-semibold">Por que aconteceu</h2>
                    {analyzing ? (
                        <p className="mt-2 flex items-center gap-2 text-sm text-muted" role="status">
                            <Loader2 className="size-4 animate-spin" /> O supervisor está comparando as respostas com o prompt. Leva cerca de um minuto.
                        </p>
                    ) : null}
                    {alert.status === null ? (
                        <p className="mt-2 text-sm text-muted">Este aviso ainda não foi analisado. Peça a análise para ver a causa e a correção sugerida.</p>
                    ) : null}
                    {alert.error ? <p className="mt-2 text-sm text-danger">A análise falhou: {alert.error}</p> : null}
                    {alert.diagnosis && !analyzing ? (
                        <div className="mt-2 space-y-2">
                            {alert.cause ? <Badge tone="warning">{alert.cause}</Badge> : null}
                            <p className="max-w-[70ch] text-sm leading-relaxed whitespace-pre-wrap">{alert.diagnosis}</p>
                            <p className="text-xs text-muted">
                                Análise de {alert.supervisor} sobre a versão {alert.version} do prompt
                                {alert.modelLabel ? ` · ${alert.modelLabel}` : ''}
                                {alert.costMicros !== null ? ` · ${usd(alert.costMicros)}` : ''}
                            </p>
                        </div>
                    ) : null}
                    {auth.user?.canOperate && !alert.closedAt ? (
                        <div className="mt-4 flex flex-wrap gap-2">
                            {!analyzing ? (
                                <Button size="sm" variant={alert.status === 'pronta' ? 'secondary' : 'primary'} disabled={busy} onClick={analyze}>
                                    <RefreshCw className="size-4" /> {alert.status === null ? 'Analisar a causa' : 'Analisar de novo'}
                                </Button>
                            ) : null}
                            <Button size="sm" variant="ghost" disabled={busy} onClick={() => void dismiss()}>
                                Dispensar aviso
                            </Button>
                            {error ? <span className="self-center text-sm text-danger">Não foi possível dispensar. Tente de novo.</span> : null}
                        </div>
                    ) : null}
                </section>

                {alert.status === 'pronta' || proposals.length > 0 ? (
                    <section>
                        <h2 className="text-lg font-semibold">Correção sugerida</h2>
                        <p className="mt-1 mb-4 text-sm text-muted">
                            {proposals.length === 0
                                ? 'O supervisor não viu uma mudança a fazer. Se concordar, dispense o aviso.'
                                : pending === 0
                                  ? 'Todas as correções já foram decididas.'
                                  : canDecide
                                    ? 'Nada muda até você aprovar. Depois da última decisão, o aviso se fecha.'
                                    : 'Nada muda até uma pessoa administradora aprovar.'}
                        </p>
                        <div className="space-y-4">
                            {proposals.map((p) => (
                                <ProposalCard key={p.id} proposal={p} canDecide={canDecide} base={`${base}/gestao`} showAlert={false} />
                            ))}
                        </div>
                        {alert.discarded.length > 0 ? (
                            <div className="mt-4 text-xs text-muted">
                                <p className="font-medium">Sugestões que o sistema descartou</p>
                                {alert.discarded.map((d, i) => (
                                    <p key={i}>
                                        {d.titulo || '(sem título)'}: {d.motivo}
                                    </p>
                                ))}
                            </div>
                        ) : null}
                    </section>
                ) : null}

                <section>
                    <h2 className="text-lg font-semibold">O que ele fez ({cases.length})</h2>
                    {cases.length === 0 ? <p className="mt-2 text-sm text-muted">Este aviso é antigo e não guardou os casos, ou as avaliações foram corrigidas.</p> : null}
                    <ol className="mt-4 space-y-4">
                        {cases.map((c) => (
                            <CaseItem key={c.id} item={c} agent={agent} base={base} />
                        ))}
                    </ol>
                </section>
            </div>
        </AppLayout>
    );
}

function CaseItem({ item: c, agent, base }: { item: Case; agent: ReviewAgent; base: string }) {
    return (
        <li className="rounded-3xl border border-line p-5 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                {c.types.map((t) => (
                    <Badge key={t} tone="danger">
                        {t}
                    </Badge>
                ))}
                <span className="flex-1" />
                <span className="text-xs text-muted">
                    {dateTime(c.at)}
                    {c.version !== null ? ` · prompt v${c.version}` : ''}
                </span>
            </div>

            {c.said || c.right ? (
                <dl className="mt-4 grid gap-4 md:grid-cols-2">
                    <div>
                        <dt className="text-xs font-medium text-danger">O erro</dt>
                        <dd className="mt-1">{c.said}</dd>
                    </div>
                    <div>
                        <dt className="text-xs font-medium text-success">O certo</dt>
                        <dd className="mt-1">{c.right}</dd>
                    </div>
                </dl>
            ) : (
                <p className="mt-4">{c.summary}</p>
            )}

            <details className="mt-4">
                <summary className="cursor-pointer text-accent">Ver a conversa deste momento</summary>
                <div className="mt-3 space-y-3">
                    {c.client.map((text, i) => (
                        <Bubble key={`c${i}`} who="Cliente" text={text} />
                    ))}
                    {c.reply.map((text, i) => (
                        <Bubble key={`r${i}`} who={agent.name} agent={agent} text={text} />
                    ))}
                    {c.replaced ? (
                        <>
                            <p className="text-xs text-muted">O supervisor trocou essa resposta antes do envio. O cliente recebeu:</p>
                            {c.correction.map((text, i) => (
                                <Bubble key={`s${i}`} who="Resposta enviada" text={text} />
                            ))}
                        </>
                    ) : null}
                    {c.conversationId ? (
                        <Link href={`${base}/conversas/${c.conversationId}`} className="inline-block text-accent hover:underline">
                            Abrir a conversa inteira
                        </Link>
                    ) : null}
                </div>
            </details>
        </li>
    );
}

function Bubble({ who, text, agent }: { who: string; text: string; agent?: ReviewAgent }) {
    return (
        <div className="rounded-2xl bg-surface-2 px-4 py-3">
            <p className="flex items-center gap-1.5 text-xs text-muted">
                {agent ? <AgentAvatar shape={agent.shape} color={agent.color} size={16} /> : null}
                {who}
            </p>
            <p className="mt-1 whitespace-pre-wrap">{text}</p>
        </div>
    );
}
