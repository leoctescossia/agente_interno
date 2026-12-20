import { ArrowDown, ArrowUp, Brain, Flame, Frown, Meh, Smile } from 'lucide-react';
import { useState } from 'react';
import { cn } from '@/lib/cn';

/** Bem-estar dos agentes (D-151): sinais da operação de 0 a 100, sempre com o cálculo aberto. */
export type MoodState = 'feliz' | 'tranquilo' | 'insatisfeito' | 'sobrecarregado' | 'delirando';
export type LevelKey = 'felicidade' | 'satisfacao' | 'sobrecarga' | 'delirio';

export interface Level {
    valor: number | null;
    partes: { label: string; valor: string; pontos: number; peso: number }[];
}

export interface Mood {
    estado: MoodState | null;
    tendencia: number | null;
    niveis: Partial<Record<LevelKey, Level>>;
}

export const MOOD: Record<MoodState, { label: string; icon: typeof Smile; tone: string; warn: boolean }> = {
    feliz: { label: 'Feliz', icon: Smile, tone: 'text-success', warn: false },
    tranquilo: { label: 'Tranquilo', icon: Meh, tone: 'text-muted', warn: false },
    insatisfeito: { label: 'Insatisfeito', icon: Frown, tone: 'text-warning', warn: false },
    sobrecarregado: { label: 'Sobrecarregado', icon: Flame, tone: 'text-warning', warn: true },
    delirando: { label: 'Delirando', icon: Brain, tone: 'text-danger', warn: true },
};

export const LEVELS: { key: LevelKey; label: string; help: string }[] = [
    { key: 'felicidade', label: 'Felicidade', help: 'mais é melhor' },
    { key: 'satisfacao', label: 'Satisfação', help: 'mais é melhor' },
    { key: 'sobrecarga', label: 'Sobrecarga', help: 'mais é pior' },
    { key: 'delirio', label: 'Delírio', help: 'mais é pior' },
];

export function MoodLevels({ mood }: { mood: Mood }) {
    const [open, setOpen] = useState<LevelKey | null>(null);
    const state = mood.estado ? MOOD[mood.estado] : null;
    const Icon = state?.icon ?? Meh;
    return (
        <div>
            <p className="flex items-center gap-1.5 text-sm font-medium">
                <Icon className={cn('size-4', state?.tone ?? 'text-faint')} />
                {state?.label ?? 'Poucos dados para avaliar'}
                {mood.tendencia !== null && mood.tendencia !== 0 ? (
                    <span className="inline-flex items-center text-xs font-normal text-muted">
                        {mood.tendencia > 0 ? <ArrowUp className="size-3" /> : <ArrowDown className="size-3" />}
                        {mood.tendencia > 0 ? 'melhorou' : 'piorou'} {Math.abs(mood.tendencia)} desde ontem
                    </span>
                ) : null}
            </p>
            <ul className="mt-2 space-y-1">
                {LEVELS.filter((l) => mood.niveis[l.key]).map((l) => {
                    const level = mood.niveis[l.key]!;
                    return (
                        <li key={l.key}>
                            <button
                                type="button"
                                disabled={level.valor === null}
                                aria-expanded={open === l.key}
                                onClick={() => setOpen(open === l.key ? null : l.key)}
                                className="grid w-full grid-cols-[5.5rem_minmax(0,1fr)_4.5rem] items-center gap-2 rounded-lg py-0.5 text-left text-sm enabled:hover:bg-surface-2"
                                title={`${l.label}: ${l.help}. Clique para ver o motivo.`}
                            >
                                <span className="text-muted">{l.label}</span>
                                <span className="h-1.5 overflow-hidden rounded-full bg-surface-3">
                                    <span className="block h-full rounded-full bg-accent" style={{ width: `${level.valor ?? 0}%` }} />
                                </span>
                                <span className={cn('text-right tabular-nums', level.valor === null ? 'text-xs text-faint' : 'font-semibold')}>{level.valor ?? 'sem dados'}</span>
                            </button>
                            {open === l.key ? (
                                <ul className="mt-1 mb-2 space-y-1 rounded-xl bg-surface-2 p-2.5 text-xs">
                                    <li className="text-faint">De 0 a 100, {l.help}.</li>
                                    {level.partes.map((p) => (
                                        <li key={p.label} className="flex justify-between gap-3">
                                            <span>
                                                {p.label}: <span className="text-muted">{p.valor}</span>
                                            </span>
                                            <span className="shrink-0 text-muted tabular-nums">{p.peso > 0 && p.peso < 100 ? `${p.pontos} × ${p.peso}%` : null}</span>
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
            <p className="mt-1.5 text-[11px] text-faint">Últimas 24 horas. São sinais do trabalho, não sentimentos.</p>
        </div>
    );
}

export interface MoodHistory {
    id: string;
    name: string;
    shape: string;
    color: string;
    days: ({ dia: string } & Partial<Record<LevelKey, number | null>>)[];
}

const shortDay = (iso: string) => iso.split('-').reverse().slice(0, 2).join('/');

/** Um nível por dia: uma linha só, escala fixa de 0 a 100; dia sem dados interrompe a linha. */
export function MoodLine({ days, level }: { days: MoodHistory['days']; level: (typeof LEVELS)[number] }) {
    const [hover, setHover] = useState<number | null>(null);
    const W = 240;
    const H = 64;
    const x = (i: number) => 6 + (i * (W - 12)) / Math.max(1, days.length - 1);
    const y = (v: number) => 6 + ((100 - v) * (H - 12)) / 100;
    const points = days.map((d, i) => ({ i, dia: d.dia, v: d[level.key] ?? null }));
    const known = points.filter((p): p is typeof p & { v: number } => p.v !== null);
    const last = known[known.length - 1];
    const shown = hover !== null ? points[hover] : last;
    const path = points.map((p, i) => (p.v === null ? '' : `${i > 0 && points[i - 1].v !== null ? 'L' : 'M'}${x(i)} ${y(p.v)}`)).join('');
    return (
        <figure className="min-w-0">
            <figcaption className="flex items-baseline justify-between gap-2 text-xs">
                <span>
                    <span className="font-medium">{level.label}</span> <span className="text-faint">{level.help}</span>
                </span>
                <span className="whitespace-nowrap text-muted tabular-nums">
                    {shown ? (
                        <>
                            {shortDay(shown.dia)} <strong className="text-sm text-fg">{shown.v ?? 'sem dados'}</strong>
                        </>
                    ) : null}
                </span>
            </figcaption>
            {known.length === 0 ? (
                <p className="flex h-16 items-center text-xs text-faint">Ainda sem dados.</p>
            ) : (
                <svg
                    viewBox={`0 0 ${W} ${H}`}
                    className="mt-1 h-16 w-full"
                    preserveAspectRatio="none"
                    role="img"
                    aria-label={`${level.label} por dia: ${known.map((p) => `${shortDay(p.dia)} ${p.v}`).join(', ')}`}
                    onPointerMove={(e) => {
                        const box = e.currentTarget.getBoundingClientRect();
                        const at = ((e.clientX - box.left) / box.width) * W;
                        setHover(Math.max(0, Math.min(days.length - 1, Math.round(((at - 6) * (days.length - 1)) / (W - 12)))));
                    }}
                    onPointerLeave={() => setHover(null)}
                >
                    {[0, 50, 100].map((v) => (
                        <line key={v} x1="0" x2={W} y1={y(v)} y2={y(v)} stroke="var(--line)" vectorEffect="non-scaling-stroke" />
                    ))}
                    {hover !== null ? <line x1={x(hover)} x2={x(hover)} y1="0" y2={H} stroke="var(--muted)" vectorEffect="non-scaling-stroke" /> : null}
                    <path d={path} fill="none" stroke="var(--accent)" strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
                    {/* Traço de comprimento zero: ponto redondo mesmo com o desenho esticado. */}
                    {known
                        .filter((p) => p.i === hover || p === last || (points[p.i - 1]?.v ?? null) === null)
                        .map((p) => (
                            <path key={p.i} d={`M${x(p.i)} ${y(p.v)}h0`} stroke="var(--accent)" strokeWidth="8" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
                        ))}
                </svg>
            )}
        </figure>
    );
}
