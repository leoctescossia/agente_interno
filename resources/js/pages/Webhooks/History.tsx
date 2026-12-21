import { Link, router, usePage } from '@inertiajs/react';
import { Dialog } from '@/components/Dialog';
import { Empty, Json, Pager, type Paged, PageHeader, Table, Td } from '@/components/data';
import { Badge, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime, ms } from '@/lib/format';

interface Row {
    id: string;
    receivedAt: string;
    team: string;
    method: string;
    ip: string | null;
    contact: string | null;
    messages: number;
    httpStatus: number | null;
    result: string | null;
    errorCode: string | null;
    durationMs: number | null;
}

interface Detail extends Row {
    headers: Record<string, string>;
    body: string | null;
    bodyBytes: number;
    bodyTruncated: boolean;
    errorDetail: string | null;
    response: string | null;
    userAgent: string | null;
}

interface Props {
    receipts: Paged<Row>;
    selected: Detail | null;
    filters: { equipe?: string; resultado?: string; contato?: string };
    teams: { id: string; name: string }[];
    results: string[];
    retentionDays: number;
}

const RESULT_LABEL: Record<string, string> = {
    respondida: 'Respondida',
    processando: 'Processando',
    sem_resposta: 'Sem resposta',
    ia_desligada: 'IA desligada',
    rejeitada: 'Recusada',
    erro: 'Erro',
};

const tone = (r: Row): 'success' | 'danger' | 'warning' | 'neutral' => {
    if (r.httpStatus === null) return 'warning';
    if (r.httpStatus >= 400) return 'danger';
    return r.result === 'respondida' ? 'success' : 'neutral';
};

const label = (r: Row) => (r.httpStatus === null ? 'Sem desfecho' : r.result ? (RESULT_LABEL[r.result] ?? r.result) : 'Recebida');

/** O JSON que chegou, indentado; se não for JSON válido (ou foi cortado), mostra o texto puro. */
function pretty(text: string | null): string {
    if (!text) return '(vazio)';
    try {
        return JSON.stringify(JSON.parse(text), null, 2);
    } catch {
        return text;
    }
}

export default function WebhookHistory({ receipts, selected, filters, teams, results, retentionDays }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/webhooks/historico`;
    const filter = (patch: Record<string, string | undefined>) =>
        router.get(base, Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, v]) => v)), { preserveState: true });

    return (
        <AppLayout
            title="Histórico dos webhooks"
            header={
                <PageHeader
                    title="Histórico dos webhooks"
                    subtitle={`Tudo que cada equipe recebeu, como chegou e o que foi respondido. Guardado por ${retentionDays} dias.`}
                >
                    <Link href={`/painel/${tenant?.slug}/configuracoes`} className="text-xs text-accent hover:underline">
                        Voltar às configurações
                    </Link>
                </PageHeader>
            }
        >
            <div className="flex flex-wrap gap-2 px-6 pt-5">
                <Select className="h-9 w-56" value={filters.equipe ?? ''} onChange={(e) => filter({ equipe: e.target.value || undefined })}>
                    <option value="">Todas as equipes</option>
                    {teams.map((t) => (
                        <option key={t.id} value={t.id}>
                            {t.name}
                        </option>
                    ))}
                </Select>
                <Select className="h-9 w-48" value={filters.resultado ?? ''} onChange={(e) => filter({ resultado: e.target.value || undefined })}>
                    <option value="">Todos os resultados</option>
                    {results.map((r) => (
                        <option key={r} value={r}>
                            {RESULT_LABEL[r] ?? r}
                        </option>
                    ))}
                    <option value="sem_fim">Sem desfecho</option>
                </Select>
                <Input
                    className="h-9 w-56"
                    placeholder="Telefone do cliente"
                    defaultValue={filters.contato ?? ''}
                    onKeyDown={(e) => e.key === 'Enter' && filter({ contato: e.currentTarget.value.trim() || undefined })}
                />
            </div>
            <div className="p-4">
                {receipts.data.length === 0 ? (
                    <Empty>Nada recebido ainda{Object.keys(filters).length > 0 ? ' com estes filtros' : ''}.</Empty>
                ) : (
                    <Table head={['Recebida', 'Equipe', 'Cliente', 'Msgs', 'Resultado', 'HTTP', 'Tempo', '']}>
                        {receipts.data.map((r) => (
                            <tr key={r.id}>
                                <Td className="whitespace-nowrap">{dateTime(r.receivedAt)}</Td>
                                <Td>{r.team}</Td>
                                <Td className="text-muted">{r.contact ?? '—'}</Td>
                                <Td className="text-muted">{r.messages}</Td>
                                <Td>
                                    <Badge tone={tone(r)}>{label(r)}</Badge>
                                    {r.errorCode ? <span className="ml-2 text-xs text-muted">{r.errorCode}</span> : null}
                                </Td>
                                <Td className="text-muted">{r.httpStatus ?? '—'}</Td>
                                <Td className="text-muted">{r.durationMs !== null ? ms(r.durationMs) : '—'}</Td>
                                <Td className="text-right whitespace-nowrap">
                                    <Link href={base} data={{ ...filters, ver: r.id }} preserveScroll className="text-xs text-accent hover:underline">
                                        detalhes
                                    </Link>
                                </Td>
                            </tr>
                        ))}
                    </Table>
                )}
                <Pager page={receipts} />
            </div>

            <Dialog
                open={selected !== null}
                onOpenChange={(o) => !o && router.get(base, filters, { preserveScroll: true })}
                title={selected ? `${selected.team} · ${dateTime(selected.receivedAt)}` : ''}
                className="max-w-3xl"
            >
                {selected ? (
                    <div className="space-y-4">
                        <dl className="grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-3">
                            <Info term="Resultado" value={label(selected)} />
                            <Info term="HTTP" value={selected.httpStatus?.toString() ?? '—'} />
                            <Info term="Tempo" value={selected.durationMs !== null ? ms(selected.durationMs) : '—'} />
                            <Info term="Cliente" value={selected.contact ?? '—'} />
                            <Info term="Mensagens" value={String(selected.messages)} />
                            <Info term="Origem (IP)" value={selected.ip ?? '—'} />
                        </dl>
                        {selected.errorDetail ? <p className="rounded-2xl bg-danger/10 p-3 text-sm text-danger">{selected.errorDetail}</p> : null}
                        <div>
                            <div className="mb-1 text-[11px] font-semibold text-faint uppercase">
                                Corpo recebido ({selected.bodyBytes} bytes{selected.bodyTruncated ? ', cortado' : ''})
                            </div>
                            <Json value={pretty(selected.body)} />
                        </div>
                        <div>
                            <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Resposta enviada</div>
                            <Json value={selected.response ? pretty(selected.response) : '(sem resposta registrada)'} />
                        </div>
                        <div>
                            <div className="mb-1 text-[11px] font-semibold text-faint uppercase">Cabeçalhos</div>
                            <Json value={selected.headers} />
                        </div>
                    </div>
                ) : null}
            </Dialog>
        </AppLayout>
    );
}

function Info({ term, value }: { term: string; value: string }) {
    return (
        <div>
            <dt className="text-[11px] font-semibold text-faint uppercase">{term}</dt>
            <dd className="break-all">{value}</dd>
        </div>
    );
}
