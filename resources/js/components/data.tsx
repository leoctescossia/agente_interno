import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Badge } from '@/components/ui';
import { cn } from '@/lib/cn';

export interface Paged<T> {
    data: T[];
    next: string | null;
    prev: string | null;
    total: number;
}

export function Pager({ page, className }: { page: Paged<unknown>; className?: string }) {
    if (!page.next && !page.prev) return null;
    return (
        <div className={cn('flex items-center justify-between gap-2 px-4 py-3 text-xs text-muted', className)}>
            <span>{page.total} no total</span>
            <div className="flex gap-1">
                {page.prev ? (
                    <Link href={page.prev} preserveScroll className="inline-flex size-8 items-center justify-center rounded-full border border-line hover:bg-surface-2" aria-label="Anterior">
                        <ChevronLeft className="size-4" />
                    </Link>
                ) : null}
                {page.next ? (
                    <Link href={page.next} preserveScroll className="inline-flex size-8 items-center justify-center rounded-full border border-line hover:bg-surface-2" aria-label="Próxima">
                        <ChevronRight className="size-4" />
                    </Link>
                ) : null}
            </div>
        </div>
    );
}

export function Json({ value, className }: { value: unknown; className?: string }) {
    return (
        <pre className={cn('scroll-thin max-h-96 overflow-auto rounded-2xl bg-surface-2 p-3 font-mono text-[11px] leading-relaxed whitespace-pre-wrap', className)}>
            {typeof value === 'string' ? value : JSON.stringify(value, null, 2)}
        </pre>
    );
}

export function Empty({ children }: { children: React.ReactNode }) {
    return <div className="rounded-3xl border border-dashed border-line p-8 text-center text-sm text-muted">{children}</div>;
}

type Tone = 'neutral' | 'success' | 'danger' | 'warning' | 'accent';

const CONVERSATION: Record<string, [string, Tone]> = {
    em_andamento: ['em andamento', 'accent'],
    aguardando_cliente: ['aguardando cliente', 'neutral'],
    encerrada: ['encerrada', 'success'],
    erro: ['erro', 'danger'],
    humano: ['humano (legado)', 'warning'],
};

const DELIVERY: Record<string, [string, Tone]> = {
    pending: ['pendente', 'warning'],
    failed: ['falhou', 'warning'],
    delivered: ['entregue', 'success'],
    dead: ['morta', 'danger'],
    shadow_suppressed: ['sombra', 'neutral'],
    skipped: ['ignorada', 'neutral'],
};

const TURN: Record<string, [string, Tone]> = {
    collecting: ['coletando', 'warning'],
    processing: ['processando', 'accent'],
    committed: ['confirmado', 'success'],
    superseded: ['substituído', 'neutral'],
    discarded: ['descartado', 'neutral'],
};

export function StatusBadge({ kind, value }: { kind: 'conversation' | 'delivery' | 'turn'; value: string }) {
    const map = kind === 'conversation' ? CONVERSATION : kind === 'delivery' ? DELIVERY : TURN;
    const [label, tone] = map[value] ?? [value, 'neutral' as Tone];
    return <Badge tone={tone}>{label}</Badge>;
}

export function Table({ head, children, className }: { head: React.ReactNode[]; children: React.ReactNode; className?: string }) {
    return (
        <div className={cn('overflow-x-auto', className)}>
            <table className="w-full text-left text-sm">
                <thead>
                    <tr className="border-b border-line text-[11px] tracking-wide text-faint uppercase">
                        {head.map((h, i) => (
                            <th key={i} className="px-4 py-2 font-semibold whitespace-nowrap">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-line">{children}</tbody>
            </table>
        </div>
    );
}

export function Td({ children, className, ...props }: React.TdHTMLAttributes<HTMLTableCellElement>) {
    return (
        <td className={cn('px-4 py-2.5 align-top', className)} {...props}>
            {children}
        </td>
    );
}

export function PageHeader({ title, subtitle, children }: { title: string; subtitle?: string; children?: React.ReactNode }) {
    return (
        <>
            <div className="min-w-0 flex-1">
                <h1 className="text-base font-semibold">{title}</h1>
                {subtitle ? <p className="truncate text-xs text-muted">{subtitle}</p> : null}
            </div>
            {children}
        </>
    );
}
