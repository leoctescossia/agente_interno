import { useId } from 'react';
import { cn } from '@/lib/cn';

/**
 * Avatar de agente: uma forma colorida com "rostinho" (dois olhos), no estilo dos bots de referência.
 * Forma e cor são escolhidas pelo usuário no editor do agente.
 */
export const AGENT_SHAPES = ['gota', 'circulo', 'quadrado', 'flor', 'nuvem', 'estrela', 'pilula', 'hexagono', 'triangulo'] as const;
export type AgentShape = (typeof AGENT_SHAPES)[number];

export const AGENT_COLORS = [
    '#4fbfa8', // verde-água
    '#8b5cf6', // violeta
    '#ec4899', // rosa
    '#3b82f6', // azul
    '#4ade80', // verde
    '#f97316', // laranja
    '#ef4444', // vermelho
    '#6366f1', // índigo
    '#f59e0b', // âmbar
    '#0ea5e9', // céu
    '#a16207', // marrom
    '#14b8a6', // turquesa
] as const;

const SHAPES: Record<AgentShape, (fill: string) => React.ReactNode> = {
    gota: (f) => <path d="M32 5c0 0 22 20 22 36a22 22 0 0 1-44 0C10 25 32 5 32 5Z" fill={f} />,
    circulo: (f) => <circle cx="32" cy="33" r="26" fill={f} />,
    quadrado: (f) => <rect x="10" y="11" width="44" height="44" rx="11" transform="rotate(-12 32 33)" fill={f} />,
    flor: (f) => (
        <g fill={f}>
            <circle cx="32" cy="17" r="13" />
            <circle cx="47" cy="28" r="13" />
            <circle cx="41" cy="46" r="13" />
            <circle cx="23" cy="46" r="13" />
            <circle cx="17" cy="28" r="13" />
            <circle cx="32" cy="33" r="14" />
        </g>
    ),
    nuvem: (f) => (
        <g fill={f}>
            <circle cx="22" cy="26" r="14" />
            <circle cx="40" cy="22" r="15" />
            <circle cx="46" cy="40" r="13" />
            <circle cx="26" cy="43" r="14" />
            <circle cx="34" cy="34" r="15" />
        </g>
    ),
    estrela: (f) => (
        <path
            d="M32 4c3 0 5 10 9 15s14 7 14 13-10 9-14 14-6 15-9 15-5-10-9-15S9 38 9 32s10-8 14-13 6-15 9-15Z"
            fill={f}
        />
    ),
    pilula: (f) => <rect x="5" y="18" width="54" height="30" rx="15" transform="rotate(-14 32 33)" fill={f} />,
    hexagono: (f) => (
        <path d="M26 6.5a12 12 0 0 1 12 0l14 8.1a12 12 0 0 1 6 10.4v16a12 12 0 0 1-6 10.4l-14 8.1a12 12 0 0 1-12 0l-14-8.1A12 12 0 0 1 6 41V25a12 12 0 0 1 6-10.4Z" fill={f} />
    ),
    triangulo: (f) => <path d="M27 9a6 6 0 0 1 10 0l20 37a6 6 0 0 1-5 9H12a6 6 0 0 1-5-9Z" fill={f} />,
};

/** Posição dos olhos por forma (algumas formas têm o "rosto" mais baixo). */
const EYES_Y: Partial<Record<AgentShape, number>> = { gota: 38, triangulo: 40, pilula: 31 };

/** Expressão do rosto (D-151), só no escritório. Sem ela, os dois olhos de sempre. */
export type AgentMood = 'feliz' | 'tranquilo' | 'insatisfeito' | 'sobrecarregado' | 'delirando';

function Face({ mood, y }: { mood: AgentMood; y: number }) {
    const line = { fill: 'none', stroke: '#141414', strokeOpacity: 0.8, strokeWidth: 2.8, strokeLinecap: 'round', strokeLinejoin: 'round' } as const;
    const eyes = (d: (x: number) => string) => <path d={d(25.5) + d(38.5)} {...line} />;
    const mouth = (d: string) => <path d={d} {...line} strokeWidth={2.4} />;
    switch (mood) {
        case 'feliz':
            return (
                <>
                    {eyes((x) => `M${x - 3.5} ${y}q3.5 -5 7 0`)}
                    {mouth(`M26.5 ${y + 6}q5.5 6 11 0`)}
                </>
            );
        case 'insatisfeito':
            return (
                <>
                    {eyes((x) => `M${x} ${y - 3}v4`)}
                    {mouth(`M27 ${y + 10}q5 -5 10 0`)}
                </>
            );
        case 'sobrecarregado':
            return (
                <>
                    {eyes((x) => `M${x - 3.5} ${y - 1}h7`)}
                    {mouth(`M27 ${y + 8}q2.5 -3 5 0t5 0`)}
                    <path d={`M49 ${y - 13}c0 0 4.5 5 4.5 8.2a4.5 4.5 0 0 1-9 0c0-3.2 4.5-8.2 4.5-8.2Z`} fill="#7dd3fc" stroke="#141414" strokeOpacity="0.5" />
                </>
            );
        case 'delirando':
            return (
                <>
                    {eyes((x) => `M${x - 3} ${y - 4}l6 6M${x + 3} ${y - 4}l-6 6`)}
                    {mouth(`M25 ${y + 8}q2.4 -4 4.8 0t4.8 0t4.8 0`)}
                </>
            );
        default:
            return (
                <>
                    {eyes((x) => `M${x} ${y - 3}v4`)}
                    {mouth(`M28.5 ${y + 8}q3.5 1.6 7 0`)}
                </>
            );
    }
}

interface Props {
    shape?: AgentShape;
    color?: string;
    size?: number;
    className?: string;
    /** Anel indicando atividade (agente executando agora). */
    active?: boolean;
    title?: string;
    mood?: AgentMood | null;
}

export function AgentAvatar({ shape = 'gota', color = AGENT_COLORS[0], size = 40, className, active, title, mood }: Props) {
    const id = useId().replace(/:/g, '');
    const eyesY = EYES_Y[shape] ?? 30;

    return (
        <span className={cn('relative inline-flex shrink-0', className)} style={{ width: size, height: size }} title={title}>
            <svg viewBox="0 0 64 64" width={size} height={size} aria-hidden={title ? undefined : true} role={title ? 'img' : undefined}>
                {title ? <title>{title}</title> : null}
                <defs>
                    <radialGradient id={`hl-${id}`} cx="35%" cy="25%" r="80%">
                        <stop offset="0%" stopColor="#fff" stopOpacity="0.35" />
                        <stop offset="60%" stopColor="#fff" stopOpacity="0" />
                    </radialGradient>
                </defs>
                {SHAPES[shape](color)}
                {SHAPES[shape](`url(#hl-${id})`)}
                {mood ? (
                    <Face mood={mood} y={eyesY} />
                ) : (
                    <g fill="#141414" fillOpacity="0.78">
                        <rect x="24" y={eyesY - 6} width="4.4" height="10" rx="2.2" transform={`rotate(-10 26 ${eyesY})`} />
                        <rect x="35.6" y={eyesY - 6} width="4.4" height="10" rx="2.2" transform={`rotate(-10 38 ${eyesY})`} />
                    </g>
                )}
            </svg>
            {active ? <span className="absolute -inset-1 animate-pulse rounded-full ring-2 ring-[var(--accent)]/60" /> : null}
        </span>
    );
}
