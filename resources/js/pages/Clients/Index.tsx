import { Link, router, usePage } from '@inertiajs/react';
import { Download, Paperclip, Search } from 'lucide-react';
import { useState } from 'react';
import { Pager, type Paged, PageHeader, StatusBadge, Table, Td } from '@/components/data';
import { Badge, Button, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime } from '@/lib/format';

interface Row {
    id: string;
    phone: string | null;
    name: string | null;
    contactName: string | null;
    status: string;
    etapa: string | null;
    agent: string | null;
    files: number;
    fields: number;
    createdAt: string;
    lastInboundAt: string | null;
}

interface Filters {
    q?: string;
    status?: string;
    etapa?: string;
    atendente?: string;
    arquivos?: string;
}

interface Props {
    clients: Paged<Row>;
    filters: Filters;
    stages: string[];
    statuses: string[];
    agents: { id: string; name: string }[];
    exportMax: number;
}

export function formatPhone(phone: string | null): string {
    if (!phone) return '—';
    const m = phone.match(/^(55)(\d{2})(9?\d{4})(\d{4})$/);
    return m ? `+${m[1]} (${m[2]}) ${m[3]}-${m[4]}` : `+${phone}`;
}

export default function ClientsIndex({ clients, filters, stages, statuses, agents, exportMax }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/clientes`;
    const [q, setQ] = useState(filters.q ?? '');
    const clean = (f: Record<string, string | undefined>) => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== undefined && v !== ''));
    const filter = (patch: Record<string, string | undefined>) => router.get(base, clean({ ...filters, ...patch }), { preserveState: true, preserveScroll: true });
    const exportUrl = `${base}/exportar?${new URLSearchParams(clean({ ...filters }) as Record<string, string>).toString()}`;

    return (
        <AppLayout
            title="Clientes"
            header={
                <PageHeader title="Clientes" subtitle="Tudo que cada cliente enviou e o que o agente identificou: dados, imagens, documentos e mensagens.">
                    <a href={exportUrl}>
                        <Button variant="secondary" size="sm" type="button">
                            <Download className="size-4" /> Exportar CSV
                        </Button>
                    </a>
                </PageHeader>
            }
        >
            <div className="flex flex-wrap items-center gap-2 px-6 pt-5">
                <form
                    className="relative"
                    onSubmit={(e) => {
                        e.preventDefault();
                        filter({ q });
                    }}
                >
                    <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-faint" />
                    <Input className="h-9 w-80 pl-9" placeholder="Buscar por nome, telefone, CPF ou qualquer dado" value={q} onChange={(e) => setQ(e.target.value)} />
                </form>
                <Select className="h-9 w-44" value={filters.status ?? ''} onChange={(e) => filter({ status: e.target.value || undefined })}>
                    <option value="">Todos os status</option>
                    {statuses.map((s) => (
                        <option key={s} value={s}>
                            {s.replace('_', ' ')}
                        </option>
                    ))}
                </Select>
                <Select className="h-9 w-44" value={filters.etapa ?? ''} onChange={(e) => filter({ etapa: e.target.value || undefined })}>
                    <option value="">Todas as etapas</option>
                    {stages.map((s) => (
                        <option key={s} value={s}>
                            {s}
                        </option>
                    ))}
                </Select>
                <Select className="h-9 w-44" value={filters.atendente ?? ''} onChange={(e) => filter({ atendente: e.target.value || undefined })}>
                    <option value="">Todos os atendentes</option>
                    {agents.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.name}
                        </option>
                    ))}
                </Select>
                <label className="ml-1 inline-flex items-center gap-2 text-sm text-muted">
                    <input type="checkbox" checked={filters.arquivos === '1'} onChange={(e) => filter({ arquivos: e.target.checked ? '1' : undefined })} /> Só com arquivos
                </label>
            </div>
            <p className="px-6 pt-2 text-xs text-faint">
                {clients.total} cliente{clients.total === 1 ? '' : 's'}. A exportação leva até {exportMax} clientes do filtro atual.
            </p>
            <div className="p-4">
                <Table head={['Cliente', 'Telefone', 'Status', 'Etapa', 'Atendente', 'Dados', 'Arquivos', 'Última mensagem']}>
                    {clients.data.map((c) => (
                        <tr key={c.id} className="hover:bg-surface-2/60">
                            <Td>
                                <Link href={`${base}/${c.id}`} className="font-medium hover:underline">
                                    {c.name ?? c.contactName ?? 'Sem nome ainda'}
                                </Link>
                                {c.name && c.contactName && c.contactName !== c.name ? <div className="text-xs text-faint">no chat: {c.contactName}</div> : null}
                            </Td>
                            <Td className="whitespace-nowrap text-muted">{formatPhone(c.phone)}</Td>
                            <Td>
                                <StatusBadge kind="conversation" value={c.status} />
                            </Td>
                            <Td className="text-muted">{c.etapa ?? '—'}</Td>
                            <Td className="text-muted">{c.agent ?? '—'}</Td>
                            <Td className="text-muted">{c.fields}</Td>
                            <Td>
                                {c.files > 0 ? (
                                    <Badge>
                                        <Paperclip className="mr-1 inline size-3" />
                                        {c.files}
                                    </Badge>
                                ) : (
                                    <span className="text-faint">—</span>
                                )}
                            </Td>
                            <Td className="whitespace-nowrap text-muted">{dateTime(c.lastInboundAt)}</Td>
                        </tr>
                    ))}
                    {clients.data.length === 0 ? (
                        <tr>
                            <Td colSpan={8} className="py-10 text-center text-muted">
                                Nenhum cliente encontrado.
                            </Td>
                        </tr>
                    ) : null}
                </Table>
                <Pager page={clients} />
            </div>
        </AppLayout>
    );
}
