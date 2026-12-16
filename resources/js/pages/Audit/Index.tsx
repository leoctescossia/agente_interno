import { router, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import { Json, Pager, type Paged, PageHeader, Table, Td } from '@/components/data';
import { Badge, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime } from '@/lib/format';

interface Log {
    id: string;
    at: string;
    actor: string;
    action: string;
    subject: string | null;
    subjectId: string | null;
    reason: string | null;
    ip: string | null;
    before: unknown;
    after: unknown;
}

export default function AuditIndex({ logs, filters, actions, details }: { logs: Paged<Log>; filters: { action?: string; q?: string }; actions: string[]; details: boolean }) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/auditoria`;
    const [open, setOpen] = useState<string | null>(null);
    const [q, setQ] = useState(filters.q ?? '');
    const filter = (patch: Record<string, string | undefined>) =>
        router.get(base, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v)), { preserveState: true });

    return (
        <AppLayout title="Auditoria" header={<PageHeader title="Auditoria" subtitle="Ações humanas no painel desta empresa e as globais (usuários)." />}>
            <div className="flex gap-2 px-6 pt-5">
                <Select className="h-9 w-56" value={filters.action ?? ''} onChange={(e) => filter({ action: e.target.value || undefined })}>
                    <option value="">Todas as ações</option>
                    {actions.map((a) => (
                        <option key={a} value={a}>
                            {a}
                        </option>
                    ))}
                </Select>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        filter({ q });
                    }}
                >
                    <Input className="h-9 w-64" placeholder="Quem (e-mail)" value={q} onChange={(e) => setQ(e.target.value)} />
                </form>
            </div>
            <div className="p-4">
                <Table head={['Quando', 'Quem', 'Ação', 'Objeto', 'Motivo', '']}>
                    {logs.data.map((l) => (
                        <Fragment key={l.id}>
                            <tr>
                                <Td className="whitespace-nowrap">{dateTime(l.at)}</Td>
                                <Td className="text-muted">{l.actor}</Td>
                                <Td>
                                    <Badge>{l.action}</Badge>
                                </Td>
                                <Td className="text-xs text-muted">
                                    {l.subject ?? '—'}
                                    {l.subjectId ? <div className="font-mono text-[10px] text-faint">{l.subjectId}</div> : null}
                                </Td>
                                <Td className="text-muted">{l.reason ?? '—'}</Td>
                                <Td className="text-right">
                                    {details && (l.before !== null || l.after !== null) ? (
                                        <button type="button" className="text-xs text-accent" onClick={() => setOpen(open === l.id ? null : l.id)}>
                                            antes/depois
                                        </button>
                                    ) : null}
                                </Td>
                            </tr>
                            {open === l.id ? (
                                <tr>
                                    <Td colSpan={6}>
                                        <div className="grid gap-3 lg:grid-cols-2">
                                            <Json value={l.before} />
                                            <Json value={l.after} />
                                        </div>
                                    </Td>
                                </tr>
                            ) : null}
                        </Fragment>
                    ))}
                </Table>
                <Pager page={logs} />
            </div>
        </AppLayout>
    );
}
