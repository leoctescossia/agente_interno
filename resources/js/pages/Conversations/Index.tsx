import { Link, router, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { Pager, type Paged, PageHeader, StatusBadge, Table, Td } from '@/components/data';
import { Badge, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime, usd } from '@/lib/format';

interface Row {
    id: string;
    key: string;
    status: string;
    etapa: string | null;
    costMicros: number;
    lastInboundAt: string | null;
    shadow: boolean;
}

interface Props {
    conversations: Paged<Row>;
    filters: { q?: string; status?: string; etapa?: string; erro?: string; simulador?: string };
    stages: string[];
    statuses: string[];
}

export default function ConversationsIndex({ conversations, filters, stages, statuses }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/conversas`;
    const [q, setQ] = useState(filters.q ?? '');
    const filter = (patch: Record<string, string | undefined>) =>
        router.get(base, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v !== undefined && v !== '')), { preserveState: true, preserveScroll: true });

    return (
        <AppLayout title="Conversas" header={<PageHeader title="Conversas" subtitle="Conversas nascem pela API (ou pelo simulador). Dados pessoais aparecem mascarados." />}>
            <div className="flex flex-wrap items-center gap-2 px-6 pt-5">
                <form
                    className="relative"
                    onSubmit={(e) => {
                        e.preventDefault();
                        filter({ q });
                    }}
                >
                    <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-faint" />
                    <Input className="h-9 w-64 pl-9" placeholder="Buscar pela chave da conversa" value={q} onChange={(e) => setQ(e.target.value)} />
                </form>
                <Select className="h-9 w-48" value={filters.status ?? ''} onChange={(e) => filter({ status: e.target.value || undefined })}>
                    <option value="">Todos os status</option>
                    {statuses.map((s) => (
                        <option key={s} value={s}>
                            {s.replace('_', ' ')}
                        </option>
                    ))}
                </Select>
                <Select className="h-9 w-48" value={filters.etapa ?? ''} onChange={(e) => filter({ etapa: e.target.value || undefined })}>
                    <option value="">Todas as etapas</option>
                    {stages.map((s) => (
                        <option key={s} value={s}>
                            {s}
                        </option>
                    ))}
                </Select>
                <Select className="h-9 w-48" value={filters.simulador ?? ''} onChange={(e) => filter({ simulador: e.target.value || undefined })}>
                    <option value="">Reais e simulador</option>
                    <option value="0">Só reais</option>
                    <option value="1">Só simulador</option>
                </Select>
                <label className="ml-1 inline-flex items-center gap-2 text-sm text-muted">
                    <input type="checkbox" checked={filters.erro === '1'} onChange={(e) => filter({ erro: e.target.checked ? '1' : undefined })} /> Com erro
                </label>
            </div>
            <div className="p-4">
                <Table head={['Conversa', 'Status', 'Etapa', 'Custo', 'Última mensagem']}>
                    {conversations.data.map((c) => (
                        <tr key={c.id} className="hover:bg-surface-2/60">
                            <Td>
                                <Link href={`${base}/${c.id}`} className="font-medium hover:underline">
                                    {c.key}
                                </Link>
                                {c.shadow ? <Badge className="ml-2">sombra</Badge> : null}
                            </Td>
                            <Td>
                                <StatusBadge kind="conversation" value={c.status} />
                            </Td>
                            <Td className="text-muted">{c.etapa ?? '—'}</Td>
                            <Td className="text-muted">{usd(c.costMicros)}</Td>
                            <Td className="text-muted">{dateTime(c.lastInboundAt)}</Td>
                        </tr>
                    ))}
                    {conversations.data.length === 0 ? (
                        <tr>
                            <Td colSpan={5} className="py-10 text-center text-muted">
                                Nenhuma conversa encontrada.
                            </Td>
                        </tr>
                    ) : null}
                </Table>
                <Pager page={conversations} />
            </div>
        </AppLayout>
    );
}
