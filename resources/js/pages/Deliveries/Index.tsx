import { Link, router, useForm, usePage } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { Dialog } from '@/components/Dialog';
import { Json, Pager, type Paged, PageHeader, StatusBadge, Table, Td } from '@/components/data';
import { Badge, Button, Field, Select, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime, ms } from '@/lib/format';

interface Row {
    id: string;
    conversationId: string;
    conversationKey: string | null;
    seq: number;
    event: string;
    status: string;
    attempts: number;
    httpStatus: number | null;
    error: string | null;
    nextAttemptAt: string | null;
    deliveredAt: string | null;
    createdAt: string;
    redeliverable: boolean;
}

interface Props {
    deliveries: Paged<Row>;
    selected: (Row & { payload: unknown; attemptLog: { at: string; http: number | null; latencyMs: number; error: string | null }[] }) | null;
    filters: { status?: string; event?: string };
    statuses: string[];
    dead: number;
    canOperate: boolean;
}

export default function DeliveriesIndex(props: Props) {
    const { deliveries, selected, filters, statuses, dead, canOperate } = props;
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}`;
    const [redeliver, setRedeliver] = useState<Row | null>(null);
    const filter = (patch: Record<string, string | undefined>) =>
        router.get(`${base}/entregas`, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v)), { preserveState: true });

    return (
        <AppLayout
            title="Entregas"
            header={
                <PageHeader title="Entregas" subtitle="Callbacks assinados para o sistema chamador: tentativas, falhas e reentrega.">
                    {dead > 0 ? <Badge tone="danger">{dead} morta(s)</Badge> : null}
                </PageHeader>
            }
        >
            <div className="flex gap-2 px-6 pt-5">
                <Select className="h-9 w-48" value={filters.status ?? ''} onChange={(e) => filter({ status: e.target.value || undefined })}>
                    <option value="">Todos os status</option>
                    {statuses.map((s) => (
                        <option key={s} value={s}>
                            {s}
                        </option>
                    ))}
                </Select>
                <Select className="h-9 w-64" value={filters.event ?? ''} onChange={(e) => filter({ event: e.target.value || undefined })}>
                    <option value="">Todos os eventos</option>
                    <option value="response.ready">response.ready</option>
                    <option value="conversation.status_changed">conversation.status_changed</option>
                </Select>
            </div>
            <div className="p-4">
                <Table head={['Criada', 'Conversa', 'Seq', 'Evento', 'Status', 'Tentativas', 'HTTP', 'Último erro', '']}>
                    {deliveries.data.map((d) => (
                        <tr key={d.id}>
                            <Td className="whitespace-nowrap">{dateTime(d.createdAt)}</Td>
                            <Td>
                                <Link href={`${base}/conversas/${d.conversationId}`} className="hover:underline">
                                    {d.conversationKey}
                                </Link>
                            </Td>
                            <Td className="text-muted">{d.seq}</Td>
                            <Td className="text-muted">{d.event}</Td>
                            <Td>
                                <StatusBadge kind="delivery" value={d.status} />
                            </Td>
                            <Td className="text-muted">{d.attempts}</Td>
                            <Td className="text-muted">{d.httpStatus ?? '—'}</Td>
                            <Td className="max-w-64 truncate text-xs text-muted" title={d.error ?? ''}>
                                {d.error ?? '—'}
                            </Td>
                            <Td className="text-right whitespace-nowrap">
                                <Link href={`${base}/entregas`} data={{ ...filters, ver: d.id }} preserveScroll className="text-xs text-accent hover:underline">
                                    detalhes
                                </Link>
                                {canOperate && d.redeliverable ? (
                                    <button type="button" className="ml-3 text-xs text-warning hover:underline" onClick={() => setRedeliver(d)}>
                                        reenviar
                                    </button>
                                ) : null}
                            </Td>
                        </tr>
                    ))}
                </Table>
                <Pager page={deliveries} />
            </div>

            <Dialog open={selected !== null} onOpenChange={(o) => !o && router.get(`${base}/entregas`, filters, { preserveScroll: true })} title={selected ? `Entrega #${selected.seq}` : ''} className="max-w-3xl">
                {selected ? (
                    <div className="space-y-4">
                        <div>
                            <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Payload</div>
                            <Json value={selected.payload} />
                        </div>
                        <div>
                            <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Tentativas</div>
                            <Table head={['Quando', 'HTTP', 'Latência', 'Erro']}>
                                {selected.attemptLog.map((a, i) => (
                                    <tr key={i}>
                                        <Td>{dateTime(a.at)}</Td>
                                        <Td>{a.http ?? '—'}</Td>
                                        <Td>{ms(a.latencyMs)}</Td>
                                        <Td className="text-xs text-muted">{a.error ?? '—'}</Td>
                                    </tr>
                                ))}
                            </Table>
                        </div>
                    </div>
                ) : null}
            </Dialog>

            <RedeliverDialog delivery={redeliver} onClose={() => setRedeliver(null)} base={base} />
        </AppLayout>
    );
}

function RedeliverDialog({ delivery, onClose, base }: { delivery: Row | null; onClose: () => void; base: string }) {
    const form = useForm({ reason: '' });
    return (
        <Dialog open={delivery !== null} onOpenChange={(o) => !o && onClose()} title="Reenviar entrega" description="A entrega volta para a fila e é tentada de novo, na ordem da conversa.">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (delivery) form.post(`${base}/entregas/${delivery.id}/reenviar`, { preserveScroll: true, onSuccess: () => { form.reset(); onClose(); } });
                }}
            >
                <Field label="Motivo" error={form.errors.reason}>
                    <Textarea rows={2} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
                </Field>
                <div className="mt-5 flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        <RotateCcw className="size-4" /> Reenviar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}
