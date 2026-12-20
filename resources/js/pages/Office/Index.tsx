import { Link, usePage } from '@inertiajs/react';
import { BriefcaseBusiness, CalendarClock, Coffee, Headset, SearchCheck, Users } from 'lucide-react';
import { memo, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { PageHeader } from '@/components/data';
import { Badge } from '@/components/ui';
import { MOOD, type Mood, MoodLevels, type MoodState } from '@/components/Wellbeing';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { useExecutionChannel } from '@/lib/live';
import { usePoll } from '@/lib/poll';
import { clock, decimal, duration, type Person } from '@/lib/team';
import { daylight, Defs, DeskPiece, Kanban, Lounge, MeetingFurniture, Plant, Room, RoomName, Rug, Shelf, WaterCooler } from './furniture';
import { at, type BayInput, buildPlan, chair, chairPath, length, type Plan, type Point, slot, WIDTH } from './plan';
import { Speech } from './Speech';

type Status = 'atendendo' | 'revisando' | 'analisando' | 'reuniao' | 'livre';

interface OfficePerson extends Person {
    level: 'atendente' | 'supervisor' | 'gerente' | 'especialista_modelos';
    status: Status;
    place: 'pa' | 'sala';
    leftMeeting: boolean;
    conversation: string | null;
    mood: Mood | null;
    today: {
        conversas: number;
        vendas: number;
        nota_media: number | null;
        tme_s: number | null;
    } | null;
}

interface OfficeMeeting {
    id: string;
    team: string;
    title: string;
    participants: string[];
    startedAt: string | null;
    current: {
        kind: string;
        speaker: string | null;
        to: string | null;
        text: string;
    } | null;
}

interface Office {
    people: OfficePerson[];
    teams: {
        id: string;
        name: string;
        manager: string | null;
        agents: string[];
    }[];
    meetings: OfficeMeeting[];
    next: { team: string; title: string; at: string }[];
    feed: { at: string; agent: string; text: string; path: string }[];
    meetingsOn: boolean;
    now: string;
}

const STATUS: Record<Status, { label: string; icon: typeof Headset; chip: string }> = {
    atendendo: {
        label: 'Atendendo',
        icon: Headset,
        chip: 'bg-success text-white dark:text-black',
    },
    revisando: {
        label: 'Revisando',
        icon: SearchCheck,
        chip: 'bg-accent text-white',
    },
    analisando: {
        label: 'Analisando',
        icon: BriefcaseBusiness,
        chip: 'bg-accent text-white',
    },
    reuniao: {
        label: 'Em reunião',
        icon: Users,
        chip: 'bg-warning text-white dark:text-black',
    },
    livre: { label: 'Livre', icon: Coffee, chip: 'bg-surface-3 text-muted' },
};

const SPEED = 150; // unidades da planta por segundo

export default function OfficeIndex({ office: initial, tenantId }: { office: Office; tenantId: string }) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}`;
    const [office, setOffice] = useState(initial);
    const [selected, setSelected] = useState<string | null>(null);
    const refresh = usePoll<Office>(`${base}/escritorio/estado`, 2500, setOffice);
    useExecutionChannel(`tenant.${tenantId}.executions`, (e) => {
        if (['execution.started', 'node.started', 'execution.finished'].includes(e.type)) refresh();
    });

    const byId = useMemo(() => new Map(office.people.map((p) => [p.id, p])), [office.people]);
    const structure = JSON.stringify([office.teams, office.people.map((p) => [p.id, p.level, p.color])]);
    const plan = useMemo(() => {
        const people = new Map(office.people.map((p) => [p.id, p]));
        const taken = new Set<string>();
        const teams: BayInput[] = office.teams
            .filter((t) => people.has(t.id))
            .map((t) => {
                const mine = t.agents.filter((id) => people.has(id) && !taken.has(id));
                mine.forEach((id) => taken.add(id));
                return {
                    id: t.id,
                    name: t.name,
                    color: people.get(t.id)!.color,
                    lead: t.id,
                    people: mine,
                };
            });
        const loose = office.people.filter((p) => p.level === 'atendente' && !taken.has(p.id)).map((p) => p.id);
        if (loose.length > 0)
            teams.push({
                id: 'sem-equipe',
                name: 'Sem supervisor',
                color: '#8a8f98',
                lead: null,
                people: loose,
            });
        // O especialista em modelos trabalha na sala da gerência.
        const managers = office.people.filter((p) => p.level === 'gerente' || p.level === 'especialista_modelos');
        return buildPlan(
            teams,
            managers.map((p) => p.id),
            managers[0]?.color ?? '#8a8f98',
        );
        // Só refaz a planta quando as equipes mudam, não a cada consulta.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [structure]);

    const meeting = office.meetings[0] ?? null;
    const person = selected !== null ? byId.get(selected) : undefined;
    const working = office.people.filter((p) => p.status !== 'livre' && p.status !== 'reuniao').length;

    return (
        <AppLayout
            title="Escritório"
            header={
                <PageHeader title="Escritório" subtitle="Ao vivo: cada movimento é algo que está acontecendo agora.">
                    <div className="hidden items-center gap-2 sm:flex">
                        <Badge tone={working > 0 ? 'success' : 'neutral'}>{working} trabalhando</Badge>
                        <Badge tone={meeting ? 'warning' : 'neutral'}>{meeting ? `Reunião: ${meeting.title}` : 'Nenhuma reunião agora'}</Badge>
                    </div>
                </PageHeader>
            }
        >
            <div className="mx-auto max-w-[1400px] space-y-5 p-5">
                {office.people.length === 0 ? (
                    <p className="rounded-3xl border border-dashed border-line p-10 text-center text-sm text-muted">Publique um agente para ele ganhar uma PA aqui.</p>
                ) : (
                    <div className="relative space-y-4">
                        <Floor plan={plan} office={office} meeting={meeting} selected={selected} onSelect={(id) => setSelected(id === selected ? null : id)} />
                        {person ? <Details person={person} left={(plan.exits[person.id]?.[0].x ?? 0) > WIDTH / 2} base={base} onClose={() => setSelected(null)} /> : null}
                    </div>
                )}

                <div className={cn('grid items-start gap-4', meeting ? 'lg:grid-cols-3' : 'lg:grid-cols-2')}>
                    {meeting ? (
                        <section className="rounded-3xl border border-line p-4">
                            <h2 className="flex items-center gap-2 text-sm font-semibold">
                                <Users className="size-4 text-warning" /> {meeting.title}
                            </h2>
                            <p className="mt-2 text-sm" aria-live="polite">
                                {meeting.current ? (
                                    <>
                                        {meeting.current.speaker ? <strong>{byId.get(meeting.current.speaker)?.name}: </strong> : null}
                                        {meeting.current.text}
                                    </>
                                ) : (
                                    <span className="text-muted">Preparando a pauta e os números…</span>
                                )}
                            </p>
                            <Link href={`${base}/reunioes/${meeting.id}`} className="mt-3 inline-block text-sm font-medium text-accent hover:underline">
                                Acompanhar a reunião
                            </Link>
                        </section>
                    ) : null}

                    <section className="rounded-3xl border border-line p-4">
                        <h2 className="flex items-center gap-2 text-sm font-semibold">
                            <CalendarClock className="size-4 text-muted" /> Próximas reuniões
                        </h2>
                        {office.next.length === 0 ? (
                            <p className="mt-2 text-sm text-muted">
                                {office.meetingsOn ? 'Nenhuma equipe pronta para se reunir.' : 'As reuniões estão desligadas em Configurações.'}
                            </p>
                        ) : (
                            <ul className="mt-2 space-y-1.5 text-sm">
                                {office.next.map((n) => (
                                    <li key={n.at + n.team} className="flex gap-3">
                                        <span className="w-11 shrink-0 font-medium tabular-nums">{clock(n.at)}</span>
                                        <span className="min-w-0 text-muted">
                                            {n.title} · {n.team}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section className="rounded-3xl border border-line p-4">
                        <h2 className="text-sm font-semibold">O que acabou de acontecer</h2>
                        {office.feed.length === 0 ? <p className="mt-2 text-sm text-muted">Nada nas últimas 12 horas.</p> : null}
                        <ul className="mt-2 space-y-2 text-sm">
                            {office.feed.map((f, i) => (
                                <li key={f.at + f.path + i} className="flex gap-3">
                                    <span className="w-11 shrink-0 text-faint tabular-nums">{clock(f.at)}</span>
                                    <Link href={`${base}/${f.path}`} className="min-w-0 hover:underline">
                                        <span className="font-medium">{byId.get(f.agent)?.name ?? 'Agente'}</span> <span className="text-muted">{f.text}</span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}

function Details({
    person,
    left,
    base,
    onClose,
}: {
    person: OfficePerson;
    /** Do lado oposto ao da PA, para não tapar a pessoa. */ left: boolean;
    base: string;
    onClose: () => void;
}) {
    const s = STATUS[person.status];
    return (
        <section className={cn('rounded-3xl border border-accent/40 bg-surface p-4 shadow-soft lg:absolute lg:bottom-5 lg:z-30 lg:max-h-[calc(100%-2.5rem)] lg:w-80 lg:overflow-y-auto', left ? 'lg:left-5' : 'lg:right-5')}>
            <header className="flex items-center gap-3">
                <AgentAvatar shape={person.shape as AgentShape} color={person.color} size={40} mood={person.mood?.estado} />
                <div className="min-w-0 flex-1">
                    <h2 className="truncate text-sm font-semibold">{person.name}</h2>
                    <p className="truncate text-xs text-muted">{person.role}</p>
                </div>
                <button type="button" onClick={onClose} className="text-xs text-muted hover:text-fg">
                    fechar
                </button>
            </header>
            <p className="mt-3 text-sm">
                {s.label}
                {person.leftMeeting ? ' (saiu da reunião para isso e volta em seguida)' : ''}
                {person.conversation ? (
                    <>
                        {' · '}
                        <Link href={`${base}/conversas/${person.conversation}`} className="text-accent hover:underline">
                            ver a conversa
                        </Link>
                    </>
                ) : null}
            </p>
            {person.today ? (
                <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                    {(
                        [
                            ['Conversas hoje', String(person.today.conversas)],
                            ['Vendas hoje', String(person.today.vendas)],
                            ['Nota média', decimal(person.today.nota_media)],
                            ['Tempo de espera', duration(person.today.tme_s)],
                        ] as const
                    ).map(([label, value]) => (
                        <div key={label}>
                            <dt className="text-xs text-muted">{label}</dt>
                            <dd className="font-semibold">{value}</dd>
                        </div>
                    ))}
                </dl>
            ) : null}
            {person.mood ? (
                <div className="mt-3 border-t border-line pt-3">
                    <MoodLevels mood={person.mood} />
                </div>
            ) : null}
            <Link href={`${base}/agentes/${person.id}`} className="mt-3 inline-block text-sm font-medium text-accent hover:underline">
                Abrir agente
            </Link>
        </section>
    );
}

/** A planta: o desenho é SVG; as pessoas são botões por cima, movidos a cada quadro. */
function Floor({
    plan,
    office,
    meeting,
    selected,
    onSelect,
}: {
    plan: Plan;
    office: Office;
    meeting: OfficeMeeting | null;
    selected: string | null;
    onSelect: (id: string) => void;
}) {
    const box = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState(0);
    useLayoutEffect(() => {
        const el = box.current;
        if (!el) return;
        // Em telas estreitas a planta rola para os lados em vez de ficar ilegível.
        const measure = () => setScale(Math.max(0.62, el.clientWidth / WIDTH));
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);

    const walkers = useWalkers(plan, office, meeting);
    const status = useMemo(() => new Map(office.people.map((p) => [p.id, p])), [office.people]);
    const speaker = meeting?.current?.speaker ?? null;
    // Do lado de cima da mesa o nome vai sobre a cabeça, senão a fala o cobre.
    const above = (p: OfficePerson) => {
        const i = meeting?.participants.indexOf(p.id) ?? -1;
        return p.place === 'sala' && meeting !== null && i >= 0 && Math.sin(chair(plan.meeting, i, meeting.participants.length).angle) < -0.2;
    };

    return (
        <div
            ref={box}
            className="office scroll-thin overflow-x-auto overflow-y-hidden rounded-3xl border border-line shadow-soft"
            style={{ height: scale > 0 ? plan.height * scale + 2 : undefined }}
        >
            <div
                className="relative origin-top-left"
                style={{
                    width: WIDTH,
                    height: plan.height,
                    transform: `scale(${scale})`,
                    visibility: scale > 0 ? undefined : 'hidden',
                }}
            >
                <Drawing
                    plan={plan}
                    working={office.people
                        .filter((p) => ['atendendo', 'revisando', 'analisando'].includes(p.status))
                        .map((p) => p.id)
                        .join()}
                    seated={meeting?.participants.length ?? 0}
                    sun={daylight(new Date(office.now))}
                    screen={meeting ? meeting.title : office.next[0] ? `Próxima: ${clock(office.next[0].at)} · ${office.next[0].title.split(' (')[0]}` : 'Sem reunião marcada'}
                    live={meeting !== null}
                />
                {office.people.map((p) =>
                    plan.exits[p.id] ? (
                        <button
                            key={p.id}
                            type="button"
                            ref={(el) => walkers.register(p.id, el)}
                            onClick={() => onSelect(p.id)}
                            aria-label={`${p.name}: ${STATUS[p.status].label}${p.mood?.estado ? `, ${MOOD[p.mood.estado].label.toLowerCase()}` : ''}`}
                            className="absolute top-0 left-0 z-10 flex w-28 flex-col items-center rounded-2xl outline-offset-4 will-change-transform"
                        >
                            <span aria-hidden className="absolute top-9 h-3 w-9 rounded-full bg-black/20 blur-[2px]" />
                            <span data-body className={cn('relative flex rounded-full', speaker === p.id && 'ring-4 ring-warning/70')}>
                                <AgentAvatar shape={p.shape as AgentShape} color={p.color} size={44} active={p.status !== 'livre' && p.status !== 'reuniao'} mood={p.mood?.estado} />
                                {p.mood?.estado && MOOD[p.mood.estado].warn ? <Warning state={p.mood.estado} /> : null}
                            </span>
                            <span
                                className={cn(
                                    'max-w-28 truncate rounded-full bg-surface/95 px-2 text-[13px] leading-5 font-semibold shadow-soft',
                                    selected === p.id && 'ring-2 ring-accent',
                                    above(p) ? 'absolute bottom-full mb-1' : 'mt-1',
                                )}
                            >
                                {p.name}
                            </span>
                            {p.status !== 'reuniao' ? <Chip status={p.status} /> : null}
                        </button>
                    ) : null,
                )}
                {meeting?.current ? (
                    <Speech
                        rect={plan.meeting}
                        from={
                            speaker !== null && meeting.participants.includes(speaker)
                                ? chair(plan.meeting, meeting.participants.indexOf(speaker), meeting.participants.length).point
                                : null
                        }
                        speaker={speaker !== null ? (status.get(speaker)?.name ?? null) : null}
                        to={meeting.current.to !== null ? (status.get(meeting.current.to)?.name ?? null) : null}
                        kind={meeting.current.kind}
                        text={meeting.current.text}
                    />
                ) : null}
            </div>
        </div>
    );
}

/** Sinal sobre a cabeça de quem precisa de atenção; o motivo está nos detalhes. */
function Warning({ state }: { state: MoodState }) {
    const Icon = MOOD[state].icon;
    return (
        <span title={MOOD[state].label} className="absolute -top-2 -right-3 flex size-6 items-center justify-center rounded-full border border-line bg-surface shadow-soft">
            <Icon className={cn('size-4', MOOD[state].tone)} />
        </span>
    );
}

function Chip({ status }: { status: Status }) {
    const s = STATUS[status];
    const Icon = s.icon;
    return (
        <span className={cn('mt-0.5 inline-flex items-center gap-1 rounded-full px-1.5 text-[11px] leading-[18px] font-medium', s.chip)}>
            <Icon className="size-3" /> {s.label}
        </span>
    );
}

/**
 * Cada pessoa tem um caminho da PA à cadeira da sala e uma posição nele; andar é mover essa posição até
 * uma das pontas. Se um cliente chama no meio do caminho, ela dá meia-volta de onde estiver.
 */
function useWalkers(plan: Plan, office: Office, meeting: OfficeMeeting | null) {
    const elements = useRef(new Map<string, HTMLElement>());
    const state = useRef(
        new Map<
            string,
            {
                path: Point[];
                total: number;
                s: number;
                target: number;
                wait: number;
            }
        >(),
    );

    useEffect(() => {
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        let queue = 0;
        for (const p of office.people) {
            const exit = plan.exits[p.id];
            if (!exit) continue;
            const known = state.current.get(p.id);
            const inMeeting = meeting?.participants.includes(p.id) ?? false;
            const toRoom = p.place === 'sala' && inMeeting;
            const index = inMeeting ? meeting!.participants.indexOf(p.id) : 0;
            const path = inMeeting ? [...exit, ...chairPath(plan.meeting, index, meeting!.participants.length)] : (known?.path ?? exit);
            const total = length(path);
            const target = toRoom ? total : 0;
            if (!known) {
                state.current.set(p.id, {
                    path,
                    total,
                    s: target,
                    target,
                    wait: 0,
                });
                continue;
            }
            if (known.target !== target || known.total !== total) {
                const moved = known.target > 0 !== target > 0;
                const s = reduced ? target : Math.min(known.s, total);
                // Saem em fila, um de cada vez; quem vai atender sai na hora.
                state.current.set(p.id, {
                    path,
                    total,
                    s,
                    target,
                    wait: moved && !p.leftMeeting ? 0.45 * queue++ : 0,
                });
            }
        }
    }, [plan, office, meeting]);

    useEffect(() => {
        let frame = 0;
        let last = performance.now();
        const step = (now: number) => {
            const dt = Math.min(0.1, (now - last) / 1000);
            last = now;
            for (const [id, w] of state.current) {
                const el = elements.current.get(id);
                if (!el) continue;
                const walking = w.s !== w.target;
                if (walking) {
                    if (w.wait > 0) w.wait -= dt;
                    else w.s = w.s < w.target ? Math.min(w.target, w.s + SPEED * dt) : Math.max(w.target, w.s - SPEED * dt);
                }
                const p = at(w.path, w.s);
                el.style.transform = `translate(${p.x - 56}px, ${p.y - 22}px)`;
                const body = el.querySelector<HTMLElement>('[data-body]');
                if (body) body.style.transform = walking && w.wait <= 0 ? `translateY(${-Math.abs(Math.sin(w.s / 13)) * 5}px) rotate(${Math.sin(w.s / 13) * 5}deg)` : '';
            }
            frame = requestAnimationFrame(step);
        };
        frame = requestAnimationFrame(step);
        return () => cancelAnimationFrame(frame);
    }, []);

    return {
        register: (id: string, el: HTMLElement | null) => {
            if (el) elements.current.set(id, el);
            else elements.current.delete(id);
        },
    };
}

interface DrawingProps {
    plan: Plan;
    /** Ids de quem está trabalhando, separados por vírgula: a planta só é refeita quando isso muda. */
    working: string;
    seated: number;
    sun: boolean;
    screen: string;
    live: boolean;
}

const Drawing = memo(function Drawing({ plan, working, seated, sun, screen, live }: DrawingProps) {
    const { meeting, management, vacant } = plan;
    const on = new Set(working.split(',').filter(Boolean));
    const right = (r: { x: number; w: number }) => r.x + r.w > WIDTH - 40;
    const hall = meeting.y + meeting.h + 42;
    return (
        <svg width={WIDTH} height={plan.height} className="absolute inset-0" aria-hidden>
            <Defs id="of" />
            <rect width={WIDTH} height={plan.height} fill="url(#of-wood)" />

            <Room
                id="of"
                rect={meeting}
                tint="var(--warning)"
                door={meeting.x + meeting.w / 2}
                opening="bottom"
                windows={management ? ['top', 'left'] : ['top', 'left', 'right']}
                glass
                sun={sun}
            />
            <RoomName x={meeting.x + 18} y={meeting.y + 28}>
                Sala de reunião
            </RoomName>
            <Screen x={meeting.x + meeting.w / 2} y={meeting.y + 2} live={live}>
                {screen}
            </Screen>
            <MeetingFurniture id="of" rect={meeting} seated={Array.from({ length: seated }, (_, i) => slot(i, seated))} count={seated} />
            <Kanban id="of" x={meeting.x + meeting.w - 146} y={meeting.y + 8} />
            <Plant x={meeting.x + 34} y={meeting.y + meeting.h - 34} size={1.15} />
            <Plant x={meeting.x + meeting.w - 34} y={meeting.y + meeting.h - 34} size={1.15} />

            {management ? (
                <g>
                    <Room id="of" rect={management} tint={management.color} door={management.door} opening="bottom" windows={['top', 'right']} sun={sun} />
                    <RoomName x={management.x + 18} y={management.y + 28}>
                        {management.name}
                    </RoomName>
                    <Shelf id="of" x={management.x + management.w - 172} y={management.y + 4} w={156} />
                    {management.desks.length === 1 ? (
                        <g>
                            <Rug x={management.door} y={management.desks[0].y + 18} w={250} h={170} color={management.color} />
                        </g>
                    ) : null}
                    {management.desks.map((d) => (
                        <DeskPiece key={d.personId} id="of" desk={d} color={management.color} on={on.has(d.personId ?? '')} />
                    ))}
                    <Plant x={management.x + 34} y={management.y + management.h - 36} size={1.2} />
                    <Plant x={management.x + management.w - 34} y={management.y + management.h - 36} size={1.2} />
                </g>
            ) : null}

            {plan.bays.map((bay) => (
                <g key={bay.id}>
                    <Room id="of" rect={bay} tint={bay.color} door={bay.door} opening="top" windows={right(bay) ? ['right'] : ['left']} sun={sun} />
                    <RoomName x={bay.x + 18} y={bay.y + 28}>
                        {bay.name}
                    </RoomName>
                    {bay.desks[0]?.lead ? (
                        <g>
                            <Kanban id="of" x={bay.door + 62} y={bay.y + 12} />
                            <Shelf id="of" x={bay.x + bay.w - 74 - Math.max(0, bay.w - 560)} y={bay.y + 110} w={60 + Math.max(0, bay.w - 560)} />
                            <Plant x={bay.x + bay.w - 32} y={bay.y + 36} />
                        </g>
                    ) : null}
                    {bay.desks.map((d, i) => (
                        <DeskPiece key={d.personId ?? `vaga-${i}`} id="of" desk={d} color={bay.color} on={on.has(d.personId ?? '')} />
                    ))}
                </g>
            ))}

            {vacant ? (
                <g>
                    <Room id="of" rect={vacant} tint="#d29a5b" door={vacant.x + vacant.w / 2} opening="top" windows={['right']} sun={sun} />
                    <RoomName x={vacant.x + 18} y={vacant.y + 28}>
                        Convivência
                    </RoomName>
                    <Lounge id="of" rect={vacant} />
                </g>
            ) : null}

            <Plant x={32} y={hall} />
            <WaterCooler id="of" x={WIDTH - 34} y={hall} />
        </svg>
    );
});

/** Tela na parede da sala de reunião. */
function Screen({ x, y, live, children }: { x: number; y: number; live: boolean; children: string }) {
    return (
        <g>
            <rect x={x - 150} y={y} width="300" height="34" rx="5" fill="var(--of-metal)" />
            <rect x={x - 146} y={y + 3} width="292" height="27" rx="3" fill="#17324d" />
            {live ? (
                <circle cx={x - 132} cy={y + 17} r="4" fill="#f87171">
                    <animate attributeName="opacity" values="1;0.3;1" dur="1.6s" repeatCount="indefinite" />
                </circle>
            ) : null}
            <text x={x} y={y + 21.5} fontSize="13" fontWeight="600" fill="#dcefff" textAnchor="middle">
                {children}
            </text>
        </g>
    );
}
