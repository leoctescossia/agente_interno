import { ChartNoAxesColumn, Handshake, Megaphone, MessageCircle, Sparkles, Target, ThumbsUp } from 'lucide-react';
import { cn } from '@/lib/cn';
import { type Point, type Rect, table } from './plan';

/** Como cada tipo de fala aparece, na sala e na lista. */
export const SPEECH: Record<
    string,
    {
        label: string;
        icon: typeof Target;
        text: string;
        tint: string;
        bar: string;
    }
> = {
    elogio: {
        label: 'Elogio',
        icon: ThumbsUp,
        text: 'text-success',
        tint: 'bg-success/10',
        bar: 'bg-success',
    },
    bronca: {
        label: 'Bronca',
        icon: Megaphone,
        text: 'text-danger',
        tint: 'bg-danger/10',
        bar: 'bg-danger',
    },
    combinado: {
        label: 'Combinado',
        icon: Handshake,
        text: 'text-accent',
        tint: 'bg-accent/10',
        bar: 'bg-accent',
    },
    meta: {
        label: 'Meta',
        icon: Target,
        text: 'text-accent',
        tint: 'bg-accent/10',
        bar: 'bg-accent',
    },
    proposta: {
        label: 'Proposta',
        icon: Sparkles,
        text: 'text-warning',
        tint: 'bg-warning/10',
        bar: 'bg-warning',
    },
    numeros: {
        label: 'Números',
        icon: ChartNoAxesColumn,
        text: 'text-muted',
        tint: 'bg-surface-2',
        bar: 'bg-faint',
    },
    cobranca: {
        label: 'Meta conferida',
        icon: Target,
        text: 'text-muted',
        tint: 'bg-surface-2',
        bar: 'bg-faint',
    },
    fala: {
        label: 'Fala',
        icon: MessageCircle,
        text: 'text-muted',
        tint: 'bg-bubble',
        bar: 'bg-faint',
    },
};

/** A fala sobre a mesa, com a ponta virada para quem fala. Sem `from`, é o sistema mostrando um número. */
export function Speech({ rect, from, speaker, to, kind, text }: { rect: Rect; from: Point | null; speaker: string | null; to: string | null; kind: string; text: string }) {
    const { center, rx, ry } = table(rect);
    const look = SPEECH[kind] ?? SPEECH.fala;
    const Icon = look.icon;
    const width = rx * 2 - 30;
    const height = ry * 2 - 18;
    // A ponta sai da borda do cartão na direção da cadeira.
    const tip = from
        ? Math.abs(from.x - center.x) > width / 2
            ? {
                  left: from.x < center.x ? -6 : width - 8,
                  top: Math.max(14, Math.min(height - 26, from.y - center.y + height / 2 - 7)),
              }
            : {
                  left: Math.max(16, Math.min(width - 30, from.x - center.x + width / 2 - 7)),
                  top: from.y < center.y ? -6 : height - 8,
              }
        : null;
    return (
        <div
            key={speaker + text}
            className="office-speech absolute z-20"
            style={{
                left: center.x - width / 2,
                top: center.y - height / 2,
                width,
                height,
            }}
        >
            {tip ? <span aria-hidden className="absolute size-3.5 rotate-45 rounded-[3px] bg-surface" style={tip} /> : null}
            <div className="relative flex h-full flex-col justify-center rounded-2xl bg-surface px-4 py-2 shadow-soft">
                <p className={cn('flex items-center gap-1.5 text-[12px] leading-4 font-semibold', look.text)}>
                    <Icon className="size-3.5 shrink-0" />
                    <span className="truncate">
                        {speaker ?? 'Painel do sistema'}
                        {kind === 'fala' ? '' : ` · ${look.label}`}
                        {to ? ` para ${to}` : ''}
                    </span>
                </p>
                <p className={cn('mt-0.5 line-clamp-4', text.length > 150 ? 'text-[12px] leading-[15px]' : 'text-[14px] leading-[18px]')}>{text}</p>
            </div>
        </div>
    );
}
