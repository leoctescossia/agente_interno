import { Link, router, usePage } from '@inertiajs/react';
import { CircleCheck, CircleX, ExternalLink, RefreshCw } from 'lucide-react';
import { Dialog } from '@/components/Dialog';
import { Empty, Pager, type Paged, PageHeader, Table, Td } from '@/components/data';
import { Badge, Button, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime } from '@/lib/format';

interface Row {
    id: string;
    conversationId: string;
    phone: string | null;
    name: string | null;
    status: 'pendente' | 'concluido' | 'falhou';
    dealId: number | null;
    dealUrl: string | null;
    contactId: number | null;
    contactUrl: string | null;
    contactReused: boolean;
    notified: number[];
    attempts: number;
    pending: string[];
    error: string | null;
    createdAt: string;
}

interface Detail extends Row {
    summary: Record<string, string>;
    events: { id: string; attempt: number; step: string; ok: boolean; detail: string; at: string }[];
}

interface Props {
    exports: Paged<Row>;
    selected: Detail | null;
    filters: { situacao?: string; busca?: string };
}

const STATUS = {
    pendente: { label: 'Em andamento', tone: 'accent' },
    concluido: { label: 'Enviado', tone: 'success' },
    falhou: { label: 'Falhou', tone: 'danger' },
} as const;

const STEP: Record<string, string> = { contato: 'Contato', deal: 'Deal', arquivos: 'Arquivos', vinculo: 'Vínculo', aviso: 'Aviso', envio: 'Envio' };

export default function BitrixHistory({ exports, selected, filters }: Props) {
    const { tenant } = usePage().props;
    const settings = `/painel/${tenant?.slug}/configuracoes/bitrix`;
    const base = `${settings}/historico`;
    const filter = (patch: Record<string, string | undefined>) =>
        router.get(base, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v)), { preserveState: true });

    return (
        <AppLayout
            title="Histórico do Bitrix24"
            header={
                <PageHeader title="Histórico do Bitrix24" subtitle="Cada adesão enviada: o que foi para o Bitrix e o resultado de cada passo.">
                    <Link href={settings} className="text-xs text-accent hover:underline">
                        Voltar ao Bitrix24
                    </Link>
                </PageHeader>
            }
        >
            <div className="flex flex-wrap gap-2 px-6 pt-5">
                <Select className="h-9 w-48" aria-label="Situação" value={filters.situacao ?? ''} onChange={(e) => filter({ situacao: e.target.value || undefined })}>
                    <option value="">Todas as situações</option>
                    {Object.entries(STATUS).map(([key, s]) => (
                        <option key={key} value={key}>
                            {s.label}
                        </option>
                    ))}
                </Select>
                <Input
                    className="h-9 w-64"
                    placeholder="Telefone, nº do deal ou do contato"
                    defaultValue={filters.busca ?? ''}
                    onKeyDown={(e) => e.key === 'Enter' && filter({ busca: e.currentTarget.value.trim() || undefined })}
                />
            </div>
            <div className="p-4">
                {exports.data.length === 0 ? (
                    <Empty>Nenhum envio{Object.keys(filters).length > 0 ? ' com estes filtros' : ' ainda'}.</Empty>
                ) : (
                    <Table head={['Data', 'Cliente', 'Situação', 'Deal', 'Contato', 'Avisados', 'Tentativas', '']}>
                        {exports.data.map((e) => (
                            <tr key={e.id}>
                                <Td className="whitespace-nowrap">{dateTime(e.createdAt)}</Td>
                                <Td>
                                    {e.name ?? '—'}
                                    <span className="block text-xs text-muted">{e.phone ?? ''}</span>
                                </Td>
                                <Td>
                                    <Badge tone={STATUS[e.status].tone}>{STATUS[e.status].label}</Badge>
                                    {e.pending.length > 0 ? <span className="mt-1 block text-xs text-warning">{e.pending.length} a completar</span> : null}
                                </Td>
                                <Td>
                                    <External url={e.dealUrl} text={e.dealId} />
                                </Td>
                                <Td>
                                    <External url={e.contactUrl} text={e.contactId} />
                                </Td>
                                <Td className="text-muted">{e.notified.join(', ') || '—'}</Td>
                                <Td className="text-muted">{e.attempts}</Td>
                                <Td className="text-right whitespace-nowrap">
                                    <Link href={base} data={{ ...filters, ver: e.id }} preserveScroll className="text-xs text-accent hover:underline">
                                        detalhes
                                    </Link>
                                </Td>
                            </tr>
                        ))}
                    </Table>
                )}
                <Pager page={exports} />
            </div>

            <Dialog
                open={selected !== null}
                onOpenChange={(o) => !o && router.get(base, filters, { preserveScroll: true })}
                title={selected ? `${selected.name ?? 'Envio'} · ${dateTime(selected.createdAt)}` : ''}
                className="max-w-3xl"
            >
                {selected ? (
                    <div className="space-y-5">
                        <div className="flex flex-wrap items-center gap-3 text-sm">
                            <Badge tone={STATUS[selected.status].tone}>{STATUS[selected.status].label}</Badge>
                            {selected.contactReused ? <Badge>contato já existia</Badge> : null}
                            <Link href={`/painel/${tenant?.slug}/conversas/${selected.conversationId}`} className="text-accent hover:underline">
                                Abrir a conversa
                            </Link>
                            {selected.status === 'falhou' ? (
                                <Button type="button" size="sm" variant="secondary" onClick={() => router.post(`${settings}/envios/${selected.id}/reenviar`, {}, { preserveScroll: true })}>
                                    <RefreshCw className="size-3.5" /> Reenviar
                                </Button>
                            ) : null}
                        </div>
                        {selected.pending.length > 0 ? <p className="rounded-2xl bg-warning/10 p-3 text-sm text-warning">Completar no card: {selected.pending.join('; ')}</p> : null}
                        {selected.error ? <p className="rounded-2xl bg-danger/10 p-3 text-sm text-danger">{selected.error}</p> : null}
                        <div>
                            <h3 className="mb-2 text-[11px] font-semibold text-faint uppercase">Passos</h3>
                            {selected.events.length === 0 ? <p className="text-sm text-faint">Ainda não começou.</p> : null}
                            <ol className="space-y-2">
                                {selected.events.map((v) => (
                                    <li key={v.id} className="flex items-start gap-2 text-sm">
                                        {v.ok ? <CircleCheck className="mt-0.5 size-4 shrink-0 text-success" /> : <CircleX className="mt-0.5 size-4 shrink-0 text-danger" />}
                                        <div className="min-w-0 flex-1 break-words">
                                            <span className="font-medium">{STEP[v.step] ?? v.step}</span> · {v.detail}
                                        </div>
                                        <span className="shrink-0 text-xs text-faint">
                                            {v.attempt}ª tentativa · {dateTime(v.at)}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        </div>
                        <div>
                            <h3 className="mb-2 text-[11px] font-semibold text-faint uppercase">Dados enviados</h3>
                            <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                                {Object.entries(selected.summary).map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-xs text-muted">{label}</dt>
                                        <dd className="break-words">{value}</dd>
                                    </div>
                                ))}
                            </dl>
                        </div>
                    </div>
                ) : null}
            </Dialog>
        </AppLayout>
    );
}

function External({ url, text }: { url: string | null; text: number | null }) {
    if (text === null) return <span className="text-muted">—</span>;
    if (url === null) return <span>{text}</span>;
    return (
        <a href={url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-accent hover:underline">
            {text} <ExternalLink className="size-3" />
        </a>
    );
}
