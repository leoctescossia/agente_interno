/** Peças da planta vistas de cima. Cores em `.office` (app.css), para os temas claro e escuro. */
import type { Desk, Point, Rect } from './plan';
import { CHAIRS, SEAT, seat, table, WALL } from './plan';

export const mix = (color: string, percent: number, base: string) => `color-mix(in srgb, ${color} ${percent}%, ${base})`;

/** Claro das 6h às 18h de Brasília: muda a cor das janelas e o sol no chão. */
export function daylight(now = new Date()): boolean {
    const hour = Number(
        new Intl.DateTimeFormat('en-GB', {
            hour: '2-digit',
            hourCycle: 'h23',
            timeZone: 'America/Sao_Paulo',
        }).format(now),
    );
    return hour >= 6 && hour < 18;
}

/** `id` evita conflito quando há duas plantas na página. */
export function Defs({ id }: { id: string }) {
    return (
        <defs>
            <pattern id={`${id}-wood`} width="160" height="48" patternUnits="userSpaceOnUse">
                <rect width="160" height="48" fill="var(--of-wood)" />
                <path d="M0 0H160M0 24H160M40 0V24M120 24V48" stroke="var(--of-wood-line)" strokeWidth="1.2" fill="none" />
                <path d="M60 9h44M8 34h52M134 15h18" stroke="var(--of-wood-line)" strokeWidth="1" opacity="0.5" fill="none" />
            </pattern>
            <pattern id={`${id}-carpet`} width="44" height="44" patternUnits="userSpaceOnUse">
                <path d="M0 0H44V44" fill="none" stroke="var(--text)" strokeOpacity="0.045" strokeWidth="1.2" />
                <rect width="22" height="22" fill="var(--text)" fillOpacity="0.014" />
                <rect x="22" y="22" width="22" height="22" fill="var(--text)" fillOpacity="0.014" />
            </pattern>
            <filter id={`${id}-shadow`} x="-20%" y="-20%" width="140%" height="150%">
                <feDropShadow dx="2" dy="4" stdDeviation="3" floodColor="#000" floodOpacity="var(--of-shadow)" />
            </filter>
            <radialGradient id={`${id}-glow`}>
                <stop offset="0%" stopColor="var(--success)" stopOpacity="0.34" />
                <stop offset="100%" stopColor="var(--success)" stopOpacity="0" />
            </radialGradient>
        </defs>
    );
}

/** Piso, paredes grossas, janelas e porta de uma sala. */
export function Room({
    id,
    rect,
    tint,
    door,
    opening,
    windows,
    glass = false,
    sun,
}: {
    id: string;
    rect: Rect;
    tint: string;
    door: number;
    opening: 'top' | 'bottom';
    windows: ('top' | 'left' | 'right' | 'bottom')[];
    glass?: boolean;
    sun: boolean;
}) {
    const { x, y, w, h } = rect;
    const half = WALL / 2;
    const wallY = opening === 'top' ? y - half : y + h + half;
    const sky = sun ? '#a9dcff' : '#3b5078';
    const slots = (from: number, size: number) => {
        const n = Math.max(1, Math.floor(size / 190));
        return Array.from({ length: n }, (_, i) => from + (size / n) * (i + 0.5));
    };
    return (
        <g>
            <rect x={x} y={y} width={w} height={h} fill={mix(tint, 13, 'var(--of-floor)')} />
            <rect x={x} y={y} width={w} height={h} fill={`url(#${id}-carpet)`} />
            {/* Sombra das paredes de cima e da esquerda sobre o piso */}
            <path d={`M${x} ${y}h${w}v9H${x + 9}V${y + h}H${x}Z`} fill="#000" opacity="0.07" />
            {sun && windows.includes('top') ? slots(x, w).map((c) => <path key={c} d={`M${c - 42} ${y}h84l34 92h-84Z`} fill="#fff" opacity="var(--of-sun)" />) : null}
            <rect x={x - half} y={y - half} width={w + WALL} height={h + WALL} fill="none" stroke="var(--of-wall-edge)" strokeWidth={WALL + 3} />
            <rect x={x - half} y={y - half} width={w + WALL} height={h + WALL} fill="none" stroke="var(--of-wall)" strokeWidth={WALL} />
            {windows.map((side) => {
                const vertical = side === 'left' || side === 'right';
                return (vertical ? slots(y, h) : slots(x, w)).map((c) => {
                    const at = {
                        left: x - half,
                        right: x + w + half,
                        top: y - half,
                        bottom: y + h + half,
                    }[side];
                    return vertical ? (
                        <rect key={side + c} x={at - 3.5} y={c - 40} width="7" height="80" rx="1.5" fill={sky} stroke="var(--of-wall-edge)" strokeWidth="1" />
                    ) : (
                        <rect key={side + c} x={c - 42} y={at - 3.5} width="84" height="7" rx="1.5" fill={sky} stroke="var(--of-wall-edge)" strokeWidth="1" />
                    );
                });
            })}
            {glass ? <rect x={x + 8} y={wallY - 3} width={w - 16} height="6" fill="var(--of-glass)" /> : null}
            {/* Vão; a porta de vidro é de correr, as outras abrem para dentro */}
            <rect x={door - 28} y={wallY - WALL / 2 - 2} width="56" height={WALL + 4} fill={mix(tint, 13, 'var(--of-floor)')} />
            {glass ? null : (
                <path
                    d={opening === 'top' ? `M${door - 28} ${y + 52}A56 56 0 0 0 ${door + 24} ${y}` : `M${door - 28} ${y + h - 52}A56 56 0 0 1 ${door + 24} ${y + h}`}
                    fill="none"
                    stroke="var(--muted)"
                    strokeOpacity="0.35"
                    strokeDasharray="3 4"
                />
            )}
            {glass ? null : <rect x={door - 31} y={opening === 'top' ? y : y + h - 52} width="5" height="52" rx="1.5" fill="var(--of-desk-edge)" />}
        </g>
    );
}

export function RoomName({ x, y, children }: { x: number; y: number; children: string }) {
    return (
        <text x={x} y={y} fontSize="15" fontWeight="700" fill="var(--text)" fillOpacity="0.72">
            {children}
        </text>
    );
}

/** Cadeira de escritório; `angle` é para onde o encosto aponta (90 = para baixo). */
export function Chair({ x, y, angle = 90, color, scale = 1 }: Point & { angle?: number; color?: string; scale?: number }) {
    const seatColor = color ? mix(color, 42, 'var(--of-chair)') : 'var(--of-chair)';
    return (
        <g transform={`translate(${x} ${y}) rotate(${angle - 90}) scale(${scale})`}>
            <ellipse cx="2" cy="5" rx="24" ry="22" fill="#000" opacity="0.1" />
            <rect x="-24" y="-8" width="7" height="20" rx="3.5" fill="var(--of-chair-2)" />
            <rect x="17" y="-8" width="7" height="20" rx="3.5" fill="var(--of-chair-2)" />
            <rect x="-18" y="-16" width="36" height="34" rx="11" fill={seatColor} />
            <path d="M-19 13Q0 27 19 13" fill="none" stroke="var(--of-chair-2)" strokeWidth="8" strokeLinecap="round" />
        </g>
    );
}

export function DeskPiece({ id, desk, color, on }: { id: string; desk: Desk; color: string; on: boolean }) {
    const { x, y, lead } = desk;
    const free = desk.personId === null;
    const w = lead ? 124 : 100;
    return (
        <g opacity={free ? 0.5 : 1}>
            {on ? <ellipse cx={x} cy={y + 12} rx="92" ry="66" fill={`url(#${id}-glow)`} /> : null}
            {/* Divisória da PA */}
            {lead ? null : (
                <path
                    d={`M${x - 55} ${y + 20}V${y - 24}H${x + 55}V${y + 20}`}
                    fill="none"
                    stroke={mix(color, 55, 'var(--of-wall)')}
                    strokeWidth="5"
                    strokeLinejoin="round"
                    strokeLinecap="round"
                />
            )}
            <Chair x={x} y={y + SEAT} color={free ? undefined : color} />
            <g filter={`url(#${id}-shadow)`}>
                <rect x={x - w / 2} y={y - 19} width={w} height="37" rx="5" fill={lead ? 'var(--of-desk-lead-edge)' : 'var(--of-desk-edge)'} />
                <rect x={x - w / 2} y={y - 19} width={w} height="33" rx="5" fill={lead ? 'var(--of-desk-lead)' : 'var(--of-desk)'} />
            </g>
            {free ? null : (
                <>
                    {/* Monitor (dois na mesa de quem lidera), teclado e mouse */}
                    {(lead ? [-23, 23] : [0]).map((dx) => (
                        <g key={dx}>
                            <rect x={x + dx - 21} y={y - 15} width="42" height="11" rx="2.5" fill="var(--of-metal)" />
                            <rect x={x + dx - 18.5} y={y - 7} width="37" height="3" rx="1" fill={on ? 'var(--success)' : 'var(--of-screen)'}>
                                {on ? <animate attributeName="opacity" values="1;0.45;1" dur="1.6s" repeatCount="indefinite" /> : null}
                            </rect>
                        </g>
                    ))}
                    <rect x={x - 16} y={y + 1} width="30" height="9" rx="2" fill="var(--of-paper)" opacity="0.9" />
                    <path d={`M${x - 13} ${y + 4}h24M${x - 13} ${y + 7}h24`} stroke="var(--of-chair-2)" strokeWidth="1" strokeDasharray="2 1.4" />
                    <ellipse cx={x + 21} cy={y + 6} rx="3" ry="4.2" fill="var(--of-paper)" />
                    {/* Papéis e caneca na cor da equipe */}
                    <g transform={`rotate(-9 ${x - w / 2 + 14} ${y + 2})`}>
                        <rect x={x - w / 2 + 6} y={y - 7} width="14" height="18" rx="1" fill="var(--of-paper)" />
                        <path d={`M${x - w / 2 + 9} ${y - 3}h8M${x - w / 2 + 9} ${y}h8M${x - w / 2 + 9} ${y + 3}h5`} stroke="var(--faint)" strokeWidth="1" />
                    </g>
                    <Mug x={x + w / 2 - 12} y={y - 8} color={color} />
                </>
            )}
        </g>
    );
}

function Mug({ x, y, color }: Point & { color: string }) {
    return (
        <g>
            <circle cx={x + 6} cy={y} r="2.8" fill="none" stroke={color} strokeWidth="1.8" />
            <circle cx={x} cy={y} r="5.2" fill={color} />
            <circle cx={x} cy={y} r="3.4" fill="#5a3822" />
        </g>
    );
}

export function Plant({ x, y, size = 1 }: Point & { size?: number }) {
    return (
        <g transform={`translate(${x} ${y}) scale(${size})`}>
            <ellipse cx="3" cy="5" rx="20" ry="18" fill="#000" opacity="0.12" />
            <circle r="10" fill="var(--of-pot)" />
            {[0, 60, 120, 180, 240, 300].map((a) => (
                <path key={a} d="M0 0C-8 -7 -6 -18 0 -22C6 -18 8 -7 0 0Z" transform={`rotate(${a})`} fill="var(--of-leaf)" />
            ))}
            {[30, 90, 150, 210, 270, 330].map((a) => (
                <path key={a} d="M0 0C-5 -5 -4 -12 0 -15C4 -12 5 -5 0 0Z" transform={`rotate(${a})`} fill="var(--of-leaf-2)" />
            ))}
        </g>
    );
}

const SPINES = ['#c45b4d', '#4f7cac', '#e0a94a', '#5c9a78', '#8d6fb0', '#d98a62'];

export function Shelf({ id, x, y, w }: Point & { id: string; w: number }) {
    return (
        <g filter={`url(#${id}-shadow)`}>
            <rect x={x} y={y} width={w} height="20" rx="2" fill="var(--of-desk-edge)" />
            {Array.from({ length: Math.floor((w - 8) / 8) }, (_, i) =>
                i % 7 === 5 ? null : <rect key={i} x={x + 4 + i * 8} y={y + 4 + (i % 3)} width="6" height={13 - (i % 3)} rx="1" fill={SPINES[i % SPINES.length]} opacity="0.85" />,
            )}
        </g>
    );
}

/** Quadro de tarefas da equipe, encostado na parede. */
export function Kanban({ id, x, y }: Point & { id: string }) {
    const notes = [
        [0, 0],
        [0, 1],
        [0, 2],
        [1, 0],
        [1, 1],
        [2, 0],
    ];
    return (
        <g filter={`url(#${id}-shadow)`}>
            <rect x={x} y={y} width="132" height="50" rx="4" fill="var(--of-paper)" stroke="var(--of-wall-edge)" strokeWidth="2" />
            <path d={`M${x + 44} ${y + 5}v40M${x + 88} ${y + 5}v40`} stroke="var(--of-wall-edge)" strokeWidth="1" opacity="0.6" />
            {notes.map(([c, r]) => (
                <rect key={`${c}${r}`} x={x + 8 + c * 44} y={y + 7 + r * 13} width="28" height="10" rx="1.5" fill={['#f6c453', '#7db7e8', '#8ccf9b'][c]} />
            ))}
        </g>
    );
}

function Sofa({ id, x, y, w, angle = 0 }: Point & { id: string; w: number; angle?: number }) {
    const n = Math.max(1, Math.round(w / 48));
    return (
        <g transform={`translate(${x} ${y}) rotate(${angle})`} filter={`url(#${id}-shadow)`}>
            <rect x={-w / 2} y="-24" width={w} height="48" rx="11" fill="var(--of-sofa)" />
            {Array.from({ length: n }, (_, i) => (
                <rect key={i} x={-w / 2 + 11 + (i * (w - 22)) / n} y="-11" width={(w - 22) / n - 3} height="31" rx="6" fill="var(--of-sofa-2)" />
            ))}
        </g>
    );
}

export function Rug({ x, y, w, h, color }: Rect & { color: string }) {
    return (
        <g>
            <rect x={x - w / 2} y={y - h / 2} width={w} height={h} rx="10" fill={mix(color, 26, 'var(--of-floor)')} />
            <rect x={x - w / 2 + 7} y={y - h / 2 + 7} width={w - 14} height={h - 14} rx="6" fill="none" stroke={mix(color, 45, 'var(--of-floor)')} strokeWidth="2" />
        </g>
    );
}

/** Convivência: só cenário, ninguém anda até lá. */
export function Lounge({ id, rect }: { id: string; rect: Rect }) {
    const cx = rect.x + rect.w / 2;
    const cy = rect.y + rect.h / 2 + 22;
    return (
        <g>
            <Rug x={cx} y={cy} w={Math.min(300, rect.w - 60)} h={Math.min(190, rect.h - 110)} color="#d29a5b" />
            <Sofa id={id} x={cx} y={cy - 62} w={150} />
            <Sofa id={id} x={cx - 108} y={cy + 14} w={62} angle={-90} />
            <Sofa id={id} x={cx + 108} y={cy + 14} w={62} angle={90} />
            <g filter={`url(#${id}-shadow)`}>
                <rect x={cx - 42} y={cy - 8} width="84" height="46" rx="10" fill="var(--of-desk)" stroke="var(--of-desk-edge)" strokeWidth="2" />
                <rect x={cx - 28} y={cy + 4} width="20" height="26" rx="1.5" fill="#7db7e8" transform={`rotate(-12 ${cx - 18} ${cy + 16})`} />
                <Mug x={cx + 20} y={cy + 16} color="#d97757" />
            </g>
            {/* Balcão do café */}
            <g filter={`url(#${id}-shadow)`}>
                <rect x={rect.x + rect.w - 176} y={rect.y + 6} width="164" height="32" rx="4" fill="var(--of-desk)" stroke="var(--of-desk-edge)" strokeWidth="2" />
                <rect x={rect.x + rect.w - 162} y={rect.y + 10} width="32" height="22" rx="3" fill="var(--of-metal)" />
                <circle cx={rect.x + rect.w - 146} cy={rect.y + 24} r="4" fill="#d97757" />
                {[0, 1, 2].map((i) => (
                    <circle key={i} cx={rect.x + rect.w - 110 + i * 16} cy={rect.y + 22} r="5" fill="var(--of-paper)" stroke="var(--of-wall-edge)" />
                ))}
                <rect x={rect.x + rect.w - 54} y={rect.y + 11} width="30" height="20" rx="5" fill="var(--of-glass)" />
            </g>
            <Plant x={rect.x + 34} y={rect.y + rect.h - 36} size={1.2} />
            <Plant x={rect.x + rect.w - 34} y={rect.y + rect.h - 36} />
        </g>
    );
}

export function WaterCooler({ id, x, y }: Point & { id: string }) {
    return (
        <g filter={`url(#${id}-shadow)`}>
            <rect x={x - 13} y={y - 13} width="26" height="26" rx="5" fill="var(--of-wall)" stroke="var(--of-wall-edge)" />
            <circle cx={x} cy={y} r="9" fill="#8fcdf2" />
            <circle cx={x} cy={y} r="4" fill="#c9e8fb" />
        </g>
    );
}

/** Mobília da sala de reunião: tapete, cadeiras, mesa e um caderno para cada participante. */
export function MeetingFurniture({ id, rect, seated, count }: { id: string; rect: Rect; seated: number[]; count: number }) {
    const { center: c, rx, ry } = table(rect);
    const chairs = Math.max(CHAIRS, count);
    return (
        <g>
            <Rug x={c.x} y={c.y} w={rx * 2 + 130} h={ry * 2 + 124} color="var(--warning)" />
            {Array.from({ length: chairs }, (_, i) => {
                const s = seat(rect, i, chairs);
                return <Chair key={i} {...s.point} angle={(Math.atan2(Math.sin(s.angle) * 1.6, Math.cos(s.angle)) * 180) / Math.PI} />;
            })}
            <g filter={`url(#${id}-shadow)`}>
                <rect x={c.x - rx} y={c.y - ry} width={rx * 2} height={ry * 2 + 5} rx={ry} fill="var(--of-desk-edge)" />
                <rect x={c.x - rx} y={c.y - ry} width={rx * 2} height={ry * 2} rx={ry} fill="var(--of-desk)" />
            </g>
            <rect
                x={c.x - rx + 8}
                y={c.y - ry + 8}
                width={rx * 2 - 16}
                height={ry * 2 - 16}
                rx={ry - 8}
                fill="none"
                stroke="var(--of-desk-edge)"
                strokeOpacity="0.4"
                strokeWidth="1.5"
            />
            {seated.map((n) => {
                const { angle } = seat(rect, n, chairs);
                const p = {
                    x: c.x + Math.cos(angle) * (rx - 25),
                    y: c.y + Math.sin(angle) * (ry - 15),
                };
                return (
                    <g key={n} transform={`translate(${p.x} ${p.y}) rotate(${Math.abs(Math.cos(angle)) > 0.9 ? 90 : 0})`}>
                        <rect x="-11" y="-8" width="22" height="16" rx="2" fill="var(--of-paper)" />
                        <path d="M-7 -3h14M-7 1h14M-7 5h8" stroke="var(--faint)" strokeWidth="1" />
                    </g>
                );
            })}
            {seated.length === 0 ? <Plant x={c.x} y={c.y} size={0.7} /> : null}
        </g>
    );
}
