import { ChevronLeft, ChevronRight, Pause, Play, RotateCcw } from 'lucide-react';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { Button } from '@/components/ui';
import { cn } from '@/lib/cn';
import type { Person } from '@/lib/team';
import { daylight, Defs, Kanban, MeetingFurniture, Plant, Room } from '@/pages/Office/furniture';
import { chair, type Rect, slot, WALL } from '@/pages/Office/plan';
import { Speech, SPEECH } from '@/pages/Office/Speech';
import type { Entry } from './types';

const W = 900;
const H = 380;
const ROOM: Rect = { x: WALL, y: WALL, w: W - WALL * 2, h: H - WALL * 2 };

/** Tempo de leitura da fala, na reprodução. */
const readingTime = (text: string) => Math.max(2800, Math.min(11000, 1200 + text.length * 48));

interface Props {
    title: string;
    participants: string[];
    people: Record<string, Person>;
    entries: Entry[];
    happening: boolean;
    startedAt: string | null;
    /** Fala escolhida na lista; a cena pula para ela. */
    index: number;
    onIndex: (index: number) => void;
}

/** A sala vista de cima: ao vivo acompanha a última fala; depois, dá para rever a reunião fala por fala. */
export function MeetingScene({ title, participants, people, entries, happening, startedAt, index, onIndex }: Props) {
    const box = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState(0);
    const [playing, setPlaying] = useState(false);
    useLayoutEffect(() => {
        const el = box.current;
        if (!el) return;
        const measure = () => setScale(Math.max(0.55, el.clientWidth / W));
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);

    const last = entries.length - 1;
    const shown = happening ? last : Math.min(index, last);
    const entry: Entry | undefined = entries[shown];
    const sun = useMemo(() => daylight(startedAt ? new Date(startedAt) : new Date()), [startedAt]);

    useEffect(() => {
        if (!playing || happening || !entry) return;
        const timer = window.setTimeout(() => (shown < last ? onIndex(shown + 1) : setPlaying(false)), readingTime(entry.text));
        return () => window.clearTimeout(timer);
    }, [playing, happening, entry, shown, last, onIndex]);

    const present = participants.filter((id) => people[id]);
    const seatOf = (id: string) => chair(ROOM, present.indexOf(id), present.length).point;
    const from = entry?.from && present.includes(entry.from) ? entry.from : null;
    const atEnd = shown >= last;

    return (
        <section aria-label="Sala de reunião" className="overflow-hidden rounded-3xl border border-line shadow-soft">
            <div ref={box} className="office scroll-thin overflow-x-auto overflow-y-hidden" style={{ height: H * scale }}>
                <div
                    className="relative origin-top-left"
                    style={{
                        width: W,
                        height: H,
                        transform: `scale(${scale})`,
                    }}
                >
                    <svg width={W} height={H} className="absolute inset-0" aria-hidden>
                        <Defs id="mt" />
                        <Room id="mt" rect={ROOM} tint="var(--warning)" door={W / 2} opening="bottom" windows={['top', 'left', 'right']} glass sun={sun} />
                        <MeetingFurniture id="mt" rect={ROOM} seated={present.map((_, i) => slot(i, present.length))} count={present.length} />
                        <rect x={W / 2 - 160} y={WALL + 2} width="320" height="36" rx="5" fill="var(--of-metal)" />
                        <rect x={W / 2 - 156} y={WALL + 5} width="312" height="29" rx="3" fill="#17324d" />
                        <text x={W / 2} y={WALL + 24.5} fontSize="14" fontWeight="600" fill="#dcefff" textAnchor="middle">
                            {title}
                        </text>
                        <Kanban id="mt" x={W - 160} y={WALL + 8} />
                        <Plant x={46} y={46} size={1.2} />
                        <Plant x={46} y={H - 46} size={1.2} />
                        <Plant x={W - 46} y={H - 46} size={1.2} />
                    </svg>
                    {present.map((id) => {
                        const p = seatOf(id);
                        const speaking = from === id;
                        const addressed = entry?.to === id;
                        return (
                            <div key={id} className="absolute z-10" style={{ left: p.x - 25, top: p.y - 25 }}>
                                <span aria-hidden className="absolute top-10 left-1 h-3 w-10 rounded-full bg-black/20 blur-[2px]" />
                                <span
                                    className={cn(
                                        'relative flex rounded-full transition',
                                        speaking && 'scale-110 ring-4 ring-warning/70',
                                        addressed && 'ring-4',
                                        addressed && (entry?.kind === 'bronca' ? 'ring-danger/60' : entry?.kind === 'elogio' ? 'ring-success/60' : 'ring-accent/60'),
                                    )}
                                >
                                    <AgentAvatar shape={people[id].shape as AgentShape} color={people[id].color} size={50} />
                                </span>
                                <span
                                    className={cn(
                                        'absolute left-1/2 -translate-x-1/2 rounded-full bg-surface/95 px-2 text-[13px] leading-5 font-semibold whitespace-nowrap shadow-soft',
                                        p.y < H / 2 - 20 ? 'bottom-full mb-1' : 'top-full mt-1',
                                    )}
                                >
                                    {people[id].name}
                                </span>
                            </div>
                        );
                    })}
                    {entry ? (
                        <Speech
                            rect={ROOM}
                            from={from ? seatOf(from) : null}
                            speaker={from ? people[from].name : null}
                            to={entry.to ? (people[entry.to]?.name ?? null) : null}
                            kind={entry.kind}
                            text={entry.text}
                        />
                    ) : null}
                </div>
            </div>

            {happening ? (
                <p className="flex items-center gap-2 bg-surface px-4 py-3 text-sm text-muted">
                    <span className="size-2 animate-pulse rounded-full bg-danger" /> Ao vivo
                </p>
            ) : entries.length > 0 ? (
                <div className="flex items-center gap-3 bg-surface px-3 py-2.5">
                    <Button
                        size="sm"
                        onClick={() => {
                            if (!playing && atEnd) onIndex(0);
                            setPlaying(!playing);
                        }}
                    >
                        {playing ? <Pause className="size-4" /> : atEnd ? <RotateCcw className="size-4" /> : <Play className="size-4" />}
                        {playing ? 'Pausar' : atEnd ? 'Rever do começo' : 'Rever a reunião'}
                    </Button>
                    <button
                        type="button"
                        aria-label="Fala anterior"
                        disabled={shown <= 0}
                        onClick={() => onIndex(shown - 1)}
                        className="rounded-full p-1.5 text-muted hover:bg-surface-2 disabled:opacity-30"
                    >
                        <ChevronLeft className="size-4" />
                    </button>
                    <div className="flex h-6 min-w-0 flex-1 items-center gap-0.5">
                        {entries.map((e, i) => {
                            const look = SPEECH[e.kind] ?? SPEECH.fala;
                            const label = `${i + 1}. ${e.from ? (people[e.from]?.name ?? '') : 'Sistema'}: ${look.label}`;
                            return (
                                <button
                                    key={e.id}
                                    type="button"
                                    title={label}
                                    aria-label={label}
                                    aria-current={i === shown}
                                    onClick={() => onIndex(i)}
                                    className="group flex h-full min-w-0 flex-1 items-center"
                                >
                                    <span
                                        className={cn('w-full rounded-full transition-all group-hover:h-3', look.bar, i === shown ? 'h-3' : 'h-1.5', i > shown && 'opacity-35')}
                                    />
                                </button>
                            );
                        })}
                    </div>
                    <button
                        type="button"
                        aria-label="Próxima fala"
                        disabled={atEnd}
                        onClick={() => onIndex(shown + 1)}
                        className="rounded-full p-1.5 text-muted hover:bg-surface-2 disabled:opacity-30"
                    >
                        <ChevronRight className="size-4" />
                    </button>
                    <span className="w-12 text-right text-xs text-muted tabular-nums">
                        {shown + 1}/{entries.length}
                    </span>
                </div>
            ) : null}
        </section>
    );
}
