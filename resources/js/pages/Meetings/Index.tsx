import { Link, router, useForm, usePage } from '@inertiajs/react';
import { CalendarClock, ChartNoAxesColumn, Users } from 'lucide-react';
import { useMemo, useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { PageHeader } from '@/components/data';
import { Dialog } from '@/components/Dialog';
import { Markdown } from '@/components/Markdown';
import { Badge, Button, Field, Segmented, Select, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { usd } from '@/lib/format';
import { usePoll } from '@/lib/poll';
import { clock, dayAndTime, decimal, duration, GOAL, type Goal, type Metrics, percent, type Person } from '@/lib/team';
import { SPEECH } from '@/pages/Office/Speech';
import { MeetingScene } from './Scene';
import type { Entry } from './types';

type MeetingStatus = 'em_andamento' | 'concluida' | 'sem_atividade' | 'perdida' | 'falhou';

interface Row {
    id: string;
    team: string;
    kind: string;
    title: string;
    status: MeetingStatus;
    scheduledFor: string;
    request: string | null;
}

interface Detail extends Row {
    happening: boolean;
    lead: string;
    participants: string[];
    people: Record<string, Person>;
    startedAt: string | null;
    finishedAt: string | null;
    periodStart: string;
    periodEnd: string;
    requestedBy: string | null;
    entries: Entry[];
    metrics: Metrics | null;
    before: Metrics | null;
    minutes: string | null;
    goals: Goal[];
    proposals: { id: string; title: string; status: string }[];
    error: string | null;
    modelLabel: string | null;
    costMicros: number;
}

interface Props {
    meetings: Row[];
    pages: { next: string | null; prev: string | null };
    filters: { equipe: string | null; tipo: string | null };
    teams: { id: string; name: string; ready: boolean }[];
    agenda: {
        team: string;
        kind: string;
        title: string;
        lead: string;
        at: string;
    }[];
    meetingsOn: boolean;
    selected: Detail | null;
    canCall: boolean;
}

const STATUS: Record<MeetingStatus, { label: string; tone: 'neutral' | 'success' | 'danger' | 'warning' }> = {
    em_andamento: { label: 'acontecendo agora', tone: 'warning' },
    concluida: { label: 'concluída', tone: 'success' },
    sem_atividade: { label: 'sem atividade', tone: 'neutral' },
    perdida: { label: 'perdida', tone: 'danger' },
    falhou: { label: 'falhou', tone: 'danger' },
};

const KINDS = [
    ['diaria', 'Daily'],
    ['checkpoint', 'Checkpoint'],
    ['fechamento', 'Fechamento do dia'],
    ['semanal', 'Semanal'],
    ['avulsa', 'Pedidas por você'],
] as const;

export default function MeetingsIndex({ meetings, pages, filters, teams, agenda, meetingsOn, selected, canCall }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}`;
    const [calling, setCalling] = useState(false);
    const filter = (patch: Record<string, string>) => {
        const next = {
            equipe: filters.equipe ?? '',
            tipo: filters.tipo ?? '',
            ...patch,
        };
        router.get(`${base}/reunioes`, Object.fromEntries(Object.entries(next).filter(([, v]) => v !== '')), { preserveState: true, preserveScroll: true });
    };

    return (
        <AppLayout
            title="Reuniões"
            header={
                <PageHeader title="Reuniões" subtitle="Tudo o que as equipes conversam, decidem e cobram. Horário de Brasília.">
                    {canCall ? (
                        <Button size="sm" onClick={() => setCalling(true)} disabled={!teams.some((t) => t.ready)}>
                            <Users className="size-4" /> Convocar reunião
                        </Button>
                    ) : null}
                </PageHeader>
            }
        >
            <div className="grid lg:h-full lg:grid-cols-[320px_minmax(0,1fr)]">
                <div className="scroll-thin space-y-5 border-line p-4 lg:overflow-y-auto lg:border-r">
                    <section>
                        <h2 className="flex items-center gap-2 px-2 text-sm font-semibold">
                            <CalendarClock className="size-4 text-muted" /> Agenda das próximas 24 horas
                        </h2>
                        {agenda.length === 0 ? (
                            <p className="mt-2 px-2 text-sm text-muted">
                                {meetingsOn ? 'Nenhuma equipe com agentes publicados.' : 'As reuniões estão desligadas em Configurações.'}
                            </p>
                        ) : (
                            <ul className="mt-2 space-y-2 px-2 text-sm">
                                {agenda.map((a) => (
                                    <li key={a.at + a.team} className="flex gap-3">
                                        <span className="w-11 shrink-0 font-medium tabular-nums">{clock(a.at)}</span>
                                        <span className="min-w-0">
                                            {a.title}
                                            <span className="block text-xs text-muted">
                                                {a.team}, com {a.lead}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section>
                        <h2 className="px-2 text-sm font-semibold">Histórico</h2>
                        <div className="mt-2 grid grid-cols-2 gap-2">
                            <Select className="h-9 text-[13px]" aria-label="Equipe" value={filters.equipe ?? ''} onChange={(e) => filter({ equipe: e.target.value })}>
                                <option value="">Todas as equipes</option>
                                {teams.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.name}
                                    </option>
                                ))}
                            </Select>
                            <Select className="h-9 text-[13px]" aria-label="Tipo" value={filters.tipo ?? ''} onChange={(e) => filter({ tipo: e.target.value })}>
                                <option value="">Todos os tipos</option>
                                {KINDS.map(([value, label]) => (
                                    <option key={value} value={value}>
                                        {label}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        {meetings.length === 0 ? <p className="mt-3 px-2 text-sm text-muted">Nenhuma reunião ainda.</p> : null}
                        <ul className="mt-2 space-y-1">
                            {meetings.map((m) => (
                                <li key={m.id}>
                                    <Link
                                        href={`${base}/reunioes/${m.id}${window.location.search}`}
                                        preserveScroll
                                        className={cn('block rounded-2xl px-3 py-2.5 transition', selected?.id === m.id ? 'bg-surface-3' : 'hover:bg-surface-2')}
                                    >
                                        <span className="flex items-center justify-between gap-2">
                                            <span className="truncate text-sm font-medium">{m.title.split(' (')[0]}</span>
                                            <span className="shrink-0 text-xs text-faint">{dayAndTime(m.scheduledFor)}</span>
                                        </span>
                                        <span className="mt-1 flex items-center justify-between gap-2">
                                            <span className="truncate text-xs text-muted">{m.request ?? m.team}</span>
                                            <Badge tone={STATUS[m.status].tone}>{STATUS[m.status].label}</Badge>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                        {pages.next || pages.prev ? (
                            <div className="mt-3 flex justify-between px-2 text-sm">
                                {pages.prev ? (
                                    <Link href={pages.prev} className="text-accent hover:underline">
                                        Mais recentes
                                    </Link>
                                ) : (
                                    <span />
                                )}
                                {pages.next ? (
                                    <Link href={pages.next} className="text-accent hover:underline">
                                        Mais antigas
                                    </Link>
                                ) : null}
                            </div>
                        ) : null}
                    </section>
                </div>

                <div className="scroll-thin min-w-0 lg:overflow-y-auto">
                    {selected ? (
                        <MeetingDetail key={selected.id} initial={selected} base={base} />
                    ) : (
                        <p className="p-10 text-center text-sm text-muted">
                            {meetings.length > 0
                                ? 'Escolha uma reunião para ver as falas, a ata e o que foi combinado.'
                                : 'A primeira reunião aparece aqui no próximo horário da agenda, ou quando você convocar uma.'}
                        </p>
                    )}
                </div>
            </div>
            {calling ? <CallDialog base={base} teams={teams.filter((t) => t.ready)} onClose={() => setCalling(false)} /> : null}
        </AppLayout>
    );
}

function CallDialog({ base, teams, onClose }: { base: string; teams: Props['teams']; onClose: () => void }) {
    const form = useForm({
        team: teams[0]?.id ?? '',
        period: '24h',
        request: '',
    });
    return (
        <Dialog
            open
            onOpenChange={(open) => !open && onClose()}
            title="Convocar reunião"
            description="A equipe vai para a sala agora. O atendimento continua: quem receber um cliente volta para a PA."
        >
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(`${base}/reunioes`, { onSuccess: onClose });
                }}
            >
                <Field label="Equipe" error={form.errors.team}>
                    <Select value={form.data.team} onChange={(e) => form.setData('team', e.target.value)}>
                        {teams.map((t) => (
                            <option key={t.id} value={t.id}>
                                {t.name}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label="Período analisado" error={form.errors.period}>
                    <Select value={form.data.period} onChange={(e) => form.setData('period', e.target.value)}>
                        <option value="hoje">Hoje</option>
                        <option value="24h">Últimas 24 horas</option>
                        <option value="7d">Últimos 7 dias</option>
                    </Select>
                </Field>
                <Field label="Pauta (opcional)" error={form.errors.request} hint="O que você quer que a equipe discuta. Sem pauta, é um balanço do período.">
                    <Textarea rows={4} maxLength={2000} value={form.data.request} onChange={(e) => form.setData('request', e.target.value)} />
                </Field>
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" disabled={form.processing || form.data.team === ''}>
                        Convocar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

function MeetingDetail({ initial, base }: { initial: Detail; base: string }) {
    const [m, setMeeting] = useState(initial);
    const [tab, setTab] = useState<'conversa' | 'decisoes' | 'ata'>('conversa');
    const [index, setIndex] = useState(0);
    usePoll<Detail>(m.happening ? `${base}/reunioes/${m.id}/estado` : null, 2000, (next) => {
        setMeeting(next);
        if (!next.happening) router.reload({ only: ['meetings', 'agenda'] });
    });
    const firstSpeech = useMemo(
        () =>
            Math.max(
                0,
                m.entries.findIndex((e) => e.from !== null),
            ),
        [m.entries],
    );
    const system = m.entries.slice(0, firstSpeech);
    const decisions = m.entries.filter((e) => ['elogio', 'bronca', 'combinado'].includes(e.kind)).length + m.goals.length + m.proposals.length;

    return (
        <article className="mx-auto max-w-4xl space-y-5 p-6">
            <header>
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-lg font-semibold">{m.title}</h2>
                    <Badge tone={STATUS[m.status].tone}>{STATUS[m.status].label}</Badge>
                </div>
                <p className="mt-1 text-sm text-muted">
                    {m.team} · {dayAndTime(m.scheduledFor)}
                    {m.startedAt && new Date(m.startedAt).getTime() - new Date(m.scheduledFor).getTime() > 120_000 ? `, começou às ${clock(m.startedAt)}` : ''} · analisa de{' '}
                    {dayAndTime(m.periodStart)} a {dayAndTime(m.periodEnd)}
                </p>
                {m.request ? (
                    <p className="mt-2 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                        <span className="text-muted">Pauta{m.requestedBy ? ` de ${m.requestedBy}` : ''}: </span>
                        {m.request}
                    </p>
                ) : null}
            </header>

            {m.status === 'perdida' ? (
                <p className="rounded-2xl bg-surface-2 px-4 py-3 text-sm text-muted">O sistema estava desligado neste horário e a reunião passou do limite de 2 horas de atraso.</p>
            ) : null}
            {m.error ? <p className="rounded-2xl bg-danger/10 px-4 py-3 text-sm text-danger">A reunião não terminou: {m.error}</p> : null}
            {m.entries.length > 0 || m.happening ? (
                <MeetingScene
                    title={m.title}
                    participants={m.participants}
                    people={m.people}
                    entries={m.entries}
                    happening={m.happening}
                    startedAt={m.startedAt}
                    index={index}
                    onIndex={setIndex}
                />
            ) : null}
            {m.happening && !m.entries.some((e) => e.kind === 'fala') ? <p className="animate-pulse text-sm text-muted">Olhando os números e preparando a pauta…</p> : null}
            {m.metrics && m.metrics.conversas > 0 ? <Numbers now={m.metrics} before={m.before} /> : null}

            {m.entries.length > 0 ? (
                <Segmented
                    value={tab}
                    onChange={setTab}
                    options={[
                        { value: 'conversa', label: 'Conversa' },
                        {
                            value: 'decisoes',
                            label: `O que ficou decidido (${decisions})`,
                        },
                        ...(m.minutes ? [{ value: 'ata' as const, label: 'Ata' }] : []),
                    ]}
                />
            ) : null}

            {tab === 'ata' && m.minutes ? (
                <section className="rounded-3xl border border-line p-5">
                    <Markdown>{m.minutes}</Markdown>
                </section>
            ) : tab === 'decisoes' ? (
                <Decisions meeting={m} base={base} empty={decisions === 0} />
            ) : (
                <div className="space-y-4">
                    {system.length > 0 ? (
                        <section className="rounded-3xl bg-surface-2 px-5 py-4">
                            <h3 className="flex items-center gap-2 text-sm font-semibold">
                                <ChartNoAxesColumn className="size-4 text-muted" /> Na mesa antes de começar
                            </h3>
                            <ul className="mt-2 space-y-1.5 text-sm">
                                {system.map((e) => (
                                    <li key={e.id} className={cn(e.topic === 'atingida' && 'text-success', e.topic === 'nao_atingida' && 'text-danger')}>
                                        {e.text}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}
                    <ol className="space-y-1">
                        {m.entries.slice(firstSpeech).map((e, i) => (
                            <EntryItem
                                key={e.id}
                                entry={e}
                                people={m.people}
                                current={!m.happening && index === firstSpeech + i}
                                onShow={m.happening ? undefined : () => setIndex(firstSpeech + i)}
                            />
                        ))}
                    </ol>
                </div>
            )}
            {!m.happening && m.modelLabel ? (
                <p className="text-xs text-faint">
                    {m.modelLabel} · {usd(m.costMicros)}
                </p>
            ) : null}
        </article>
    );
}

export function GoalList({ goals }: { goals: Goal[] }) {
    return (
        <ul className="divide-y divide-line rounded-3xl border border-line">
            {goals.map((g) => (
                <li key={g.id} className="px-4 py-3 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{g.agent}:</span> {g.label}
                        <Badge tone={GOAL[g.status].tone}>{GOAL[g.status].label}</Badge>
                    </div>
                    <p className="mt-0.5 text-xs text-muted">
                        Partiu de {g.baseline}
                        {g.result ? `, fez ${g.result}` : ''} · até {dayAndTime(g.endsAt)}
                        {g.reason ? ` · ${g.reason}` : ''}
                    </p>
                </li>
            ))}
        </ul>
    );
}

function Numbers({ now, before }: { now: Metrics; before: Metrics | null }) {
    const items: [string, string, string | null][] = [
        ['Conversas', String(now.conversas), before ? String(before.conversas) : null],
        ['Vendas', `${now.vendas} (${percent(now.conversao_pct)})`, before ? `${before.vendas} (${percent(before.conversao_pct)})` : null],
        ['Nota', decimal(now.nota_media), before ? decimal(before.nota_media) : null],
        ['Espera', duration(now.tme_s), before ? duration(before.tme_s) : null],
        ['CSAT', percent(now.csat_pct), before ? percent(before.csat_pct) : null],
    ];
    return (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 rounded-3xl bg-surface-2 px-5 py-4 sm:grid-cols-5">
            {items.map(([label, value, old]) => (
                <div key={label}>
                    <dt className="text-xs text-muted">{label}</dt>
                    <dd className="text-sm font-semibold">{value}</dd>
                    {old !== null && before && before.conversas > 0 ? <dd className="text-xs text-faint">antes {old}</dd> : null}
                </div>
            ))}
        </dl>
    );
}

const TOPIC: Record<string, string> = {
    resultado: 'resultado',
    problema: 'problema',
    solucao: 'solução',
    prioridade: 'prioridade',
    impedimento: 'impedimento',
    aprendizado: 'aprendizado',
};

/** Uma fala; clicar mostra o momento dela na sala. */
function EntryItem({ entry: e, people, current, onShow }: { entry: Entry; people: Record<string, Person>; current: boolean; onShow?: () => void }) {
    const from = e.from ? people[e.from] : undefined;
    const to = e.to ? people[e.to] : undefined;
    const look = SPEECH[e.kind] ?? SPEECH.fala;
    const Icon = look.icon;
    const marked = e.kind !== 'fala';
    return (
        <li>
            <button
                type="button"
                disabled={!onShow}
                onClick={onShow}
                className={cn('flex w-full items-start gap-3 rounded-2xl px-2 py-2 text-left transition', current ? 'bg-accent/8' : 'enabled:hover:bg-surface-2')}
            >
                {from ? (
                    <AgentAvatar shape={from.shape as AgentShape} color={from.color} size={34} className="mt-1" />
                ) : (
                    <ChartNoAxesColumn className="mx-2 mt-2 size-[18px] text-muted" />
                )}
                <span className="min-w-0">
                    <span className="flex flex-wrap items-center gap-x-2 text-xs text-muted">
                        <span className="text-[13px] font-semibold text-fg">{from?.name ?? 'Sistema'}</span>
                        {marked ? (
                            <span className={cn('inline-flex items-center gap-1 font-semibold', look.text)}>
                                <Icon className="size-3.5" /> {look.label}
                                {to ? ` para ${to.name}` : ''}
                                {e.kind === 'proposta' ? ' (espera sua aprovação)' : ''}
                            </span>
                        ) : e.topic && TOPIC[e.topic] ? (
                            <span>{TOPIC[e.topic]}</span>
                        ) : null}
                        <span className="text-faint tabular-nums">{clock(e.at)}</span>
                    </span>
                    <span className={cn('mt-1 inline-block rounded-2xl rounded-tl-md px-4 py-2.5 text-sm whitespace-pre-wrap', look.tint)}>{e.text}</span>
                </span>
            </button>
        </li>
    );
}

/** Elogios, broncas e combinados por pessoa, depois metas e propostas. */
function Decisions({ meeting: m, base, empty }: { meeting: Detail; base: string; empty: boolean }) {
    const entries = m.entries.filter((e) => e.to !== null && ['elogio', 'bronca', 'combinado'].includes(e.kind));
    const people = [...new Set(entries.map((e) => e.to!))].filter((id) => m.people[id]);
    if (empty) return <p className="text-sm text-muted">{m.happening ? 'Nada decidido até aqui.' : 'A reunião não gerou combinados, metas nem propostas.'}</p>;
    return (
        <div className="space-y-5">
            {people.length > 0 ? (
                <div className="grid gap-3 sm:grid-cols-2">
                    {people.map((id) => (
                        <section key={id} className="rounded-3xl border border-line p-4">
                            <h3 className="flex items-center gap-2 text-sm font-semibold">
                                <AgentAvatar shape={m.people[id].shape as AgentShape} color={m.people[id].color} size={28} /> {m.people[id].name}
                            </h3>
                            <ul className="mt-3 space-y-3">
                                {entries
                                    .filter((e) => e.to === id)
                                    .map((e) => {
                                        const look = SPEECH[e.kind];
                                        const Icon = look.icon;
                                        return (
                                            <li key={e.id} className="text-sm">
                                                <span className={cn('flex items-center gap-1 text-xs font-semibold', look.text)}>
                                                    <Icon className="size-3.5" /> {look.label}
                                                </span>
                                                {e.text}
                                            </li>
                                        );
                                    })}
                            </ul>
                        </section>
                    ))}
                </div>
            ) : null}
            {m.goals.length > 0 ? (
                <section>
                    <h3 className="mb-2 text-sm font-semibold">Metas definidas</h3>
                    <GoalList goals={m.goals} />
                </section>
            ) : null}
            {m.proposals.length > 0 ? (
                <section>
                    <h3 className="mb-2 text-sm font-semibold">Propostas de mudança</h3>
                    <ul className="space-y-1.5 text-sm">
                        {m.proposals.map((p) => (
                            <li key={p.id} className="flex items-center gap-2">
                                <Badge tone={p.status === 'pendente' ? 'warning' : 'neutral'}>{p.status}</Badge>
                                <Link href={`${base}/gestao?status=${p.status}`} className="hover:underline">
                                    {p.title}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}
        </div>
    );
}
