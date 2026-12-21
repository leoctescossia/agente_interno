import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Download, FileText, FileWarning, Maximize2, MessagesSquare } from 'lucide-react';
import { useState } from 'react';
import { Dialog } from '@/components/Dialog';
import { Empty, Json, StatusBadge, Table, Td } from '@/components/data';
import { Badge, Card, Segmented } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime } from '@/lib/format';
import { formatPhone } from './Index';

interface Analysis {
    id: string;
    page: number;
    status: string;
    classification: string | null;
    subtype: string;
    confidence: number | null;
    fields: Record<string, { value?: unknown; confidence?: number } | unknown>;
    problems: string[];
    validations: Record<string, unknown>;
    appliedAt: string | null;
}

interface FileItem {
    id: string;
    kind: string;
    mime: string | null;
    filename: string | null;
    size: number | null;
    status: string;
    problem: string | null;
    at: string;
    available: boolean;
    previewUrl: string | null;
    downloadUrl: string | null;
    analyses: Analysis[];
}

interface Field {
    key: string;
    label: string;
    type: string;
    filled: boolean;
    value: string | null;
    source: string | null;
    confidence: number | null;
    confirmedAt: string | null;
    updatedAt: string | null;
}

interface Props {
    client: {
        id: string;
        key: string;
        phone: string | null;
        name: string | null;
        contact: Record<string, string>;
        status: string;
        etapa: string | null;
        stage: string | null;
        agent: string | null;
        assignedAgent: string | null;
        channel: string | null;
        createdAt: string;
        lastInboundAt: string | null;
        lastOutboundAt: string | null;
    };
    fields: Field[];
    notes: unknown[];
    core: Record<string, unknown>;
    files: FileItem[];
    messages: { id: string; direction: 'in' | 'out'; role: string; text: string; image: string | null; at: string }[];
    history: { id: string; path: string; label: string; before: string | null; after: string | null; accepted: boolean; origin: string; reason: string; actor: string | null; at: string }[];
}

type Tab = 'dados' | 'arquivos' | 'mensagens' | 'historico';

const SOURCES: Record<string, string> = {
    declarado: 'dito pelo cliente',
    confirmado: 'confirmado',
    extraido: 'lido de documento',
    inferido: 'inferido pelo agente',
    externo: 'sistema externo',
};

const CONTACT_LABELS: Record<string, string> = { nome_contato: 'Nome no chat', numero_atendimento: 'Número de atendimento' };

const bytes = (n: number | null) => (n === null ? '' : n < 1024 * 1024 ? `${Math.max(1, Math.round(n / 1024))} KB` : `${(n / 1024 / 1024).toFixed(1)} MB`);
const KIND: Record<string, string> = { image: 'Imagem', document: 'Documento', audio: 'Áudio', video: 'Vídeo', other: 'Arquivo' };

export default function ClientShow({ client, fields, notes, core, files, messages, history }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}`;
    const [tab, setTab] = useState<Tab>('dados');
    const filled = fields.filter((f) => f.filled).length;
    const title = client.name ?? client.contact.nome_contato ?? formatPhone(client.phone);

    return (
        <AppLayout
            title={title}
            header={
                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-6 py-5">
                    <div>
                        <Link href={`${base}/clientes`} className="mb-1 inline-flex items-center gap-1 text-xs text-muted hover:text-fg">
                            <ArrowLeft className="size-3.5" /> Clientes
                        </Link>
                        <h1 className="text-xl font-semibold">{title}</h1>
                        <p className="mt-1 text-sm text-muted">
                            {formatPhone(client.phone)} · primeiro contato {dateTime(client.createdAt)} · última mensagem {dateTime(client.lastInboundAt)}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge kind="conversation" value={client.status} />
                        {client.stage ?? client.etapa ? <Badge tone="accent">{client.stage ?? client.etapa}</Badge> : null}
                        {client.assignedAgent ?? client.agent ? <Badge>Atendente: {client.assignedAgent ?? client.agent}</Badge> : null}
                        <Link href={`${base}/conversas/${client.id}`} className="inline-flex items-center gap-1 text-sm text-muted hover:text-fg hover:underline">
                            <MessagesSquare className="size-4" /> Ver conversa completa
                        </Link>
                    </div>
                </div>
            }
        >
            <div className="space-y-4 p-6">
                <Segmented
                    value={tab}
                    onChange={setTab}
                    options={[
                        { value: 'dados', label: `Dados (${filled}/${fields.length})` },
                        { value: 'arquivos', label: `Arquivos (${files.length})` },
                        { value: 'mensagens', label: `Mensagens (${messages.length})` },
                        { value: 'historico', label: `Histórico (${history.length})` },
                    ]}
                />
                {tab === 'dados' ? <Data client={client} fields={fields} notes={notes} core={core} /> : null}
                {tab === 'arquivos' ? <Files files={files} /> : null}
                {tab === 'mensagens' ? <Messages messages={messages} /> : null}
                {tab === 'historico' ? <History history={history} /> : null}
            </div>
        </AppLayout>
    );
}

function Data({ client, fields, notes, core }: Pick<Props, 'client' | 'fields' | 'notes' | 'core'>) {
    const contact = Object.entries(client.contact);
    const filled = fields.filter((f) => f.filled);
    const empty = fields.filter((f) => !f.filled);
    return (
        <div className="space-y-4">
            <Card className="p-5">
                <h2 className="mb-3 text-sm font-semibold">Identificado pelo agente</h2>
                {filled.length === 0 ? (
                    <Empty>O agente ainda não guardou nenhum dado deste cliente.</Empty>
                ) : (
                    <dl className="grid gap-x-8 gap-y-4 sm:grid-cols-2 xl:grid-cols-3">
                        {filled.map((f) => (
                            <div key={f.key}>
                                <dt className="text-[11px] tracking-wide text-faint uppercase">{f.label}</dt>
                                <dd className="mt-0.5 font-medium break-words">{f.value}</dd>
                                <dd className="mt-0.5 text-xs text-faint">
                                    {f.source ? (SOURCES[f.source] ?? f.source) : null}
                                    {f.confidence !== null ? ` · ${Math.round(f.confidence * 100)}% de confiança` : ''}
                                    {f.updatedAt ?? f.confirmedAt ? ` · ${dateTime(f.updatedAt ?? f.confirmedAt)}` : ''}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </Card>
            {empty.length > 0 ? (
                <Card className="p-5">
                    <h2 className="mb-2 text-sm font-semibold">Ainda não informado</h2>
                    <div className="flex flex-wrap gap-1.5">
                        {empty.map((f) => (
                            <Badge key={f.key}>{f.label}</Badge>
                        ))}
                    </div>
                </Card>
            ) : null}
            <Card className="p-5">
                <h2 className="mb-3 text-sm font-semibold">Contato e atendimento</h2>
                <dl className="grid gap-x-8 gap-y-3 sm:grid-cols-2 xl:grid-cols-3">
                    <Item label="Telefone" value={formatPhone(client.phone)} />
                    {contact.map(([k, v]) => (
                        <Item key={k} label={CONTACT_LABELS[k] ?? k} value={String(v)} />
                    ))}
                    <Item label="Canal" value={client.channel} />
                    <Item label="Atendente" value={client.assignedAgent ?? client.agent} />
                    <Item label="Última resposta do agente" value={client.lastOutboundAt ? dateTime(client.lastOutboundAt) : null} />
                </dl>
            </Card>
            {notes.length > 0 ? (
                <Card className="p-5">
                    <h2 className="mb-2 text-sm font-semibold">Notas do agente</h2>
                    <Json value={notes} />
                </Card>
            ) : null}
            {Object.keys(core).length > 0 ? (
                <details className="rounded-2xl border border-line p-4">
                    <summary className="cursor-pointer text-sm font-semibold">Memória interna da conversa</summary>
                    <div className="mt-3">
                        <Json value={core} />
                    </div>
                </details>
            ) : null}
        </div>
    );
}

function Item({ label, value }: { label: string; value: string | null }) {
    return (
        <div>
            <dt className="text-[11px] tracking-wide text-faint uppercase">{label}</dt>
            <dd className="mt-0.5 font-medium break-words">{value ?? '—'}</dd>
        </div>
    );
}

function Files({ files }: { files: FileItem[] }) {
    const [open, setOpen] = useState<FileItem | null>(null);
    if (files.length === 0) return <Empty>Este cliente ainda não enviou arquivos.</Empty>;
    return (
        <>
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                {files.map((f) => (
                    <FileCard key={f.id} file={f} onOpen={() => setOpen(f)} />
                ))}
            </div>
            <Dialog open={open !== null} onOpenChange={(v) => !v && setOpen(null)} title={open?.filename ?? KIND[open?.kind ?? 'other'] ?? 'Arquivo'} description={open ? dateTime(open.at) : undefined} className="max-w-3xl">
                {open?.previewUrl ? (
                    open.mime?.startsWith('image/') ? (
                        <img src={open.previewUrl} alt="" className="mx-auto max-h-[70vh] rounded-xl" />
                    ) : (
                        <iframe src={open.previewUrl} title="Arquivo" className="h-[70vh] w-full rounded-xl border border-line" sandbox="" />
                    )
                ) : null}
            </Dialog>
        </>
    );
}

function FileCard({ file, onOpen }: { file: FileItem; onOpen: () => void }) {
    const isImage = file.mime?.startsWith('image/') ?? false;
    return (
        <Card className="overflow-hidden">
            <div className={cn('relative flex h-48 items-center justify-center bg-surface-2', file.available && 'cursor-zoom-in')} onClick={file.available ? onOpen : undefined}>
                {file.available && isImage && file.previewUrl ? (
                    <img src={file.previewUrl} alt="" loading="lazy" className="size-full object-cover" />
                ) : (
                    <div className="flex flex-col items-center gap-2 text-muted">
                        {file.available ? <FileText className="size-10" /> : <FileWarning className="size-10" />}
                        <span className="text-xs">{file.available ? (file.mime ?? 'arquivo') : file.status === 'purged' ? 'arquivo removido' : 'arquivo indisponível'}</span>
                    </div>
                )}
                {file.available ? <Maximize2 className="absolute top-2 right-2 size-4 rounded bg-black/40 p-0.5 text-white" /> : null}
            </div>
            <div className="space-y-2 p-4">
                <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                        <div className="truncate text-sm font-medium">{file.filename ?? KIND[file.kind] ?? 'Arquivo'}</div>
                        <div className="text-xs text-faint">
                            {KIND[file.kind] ?? file.kind} · {dateTime(file.at)}
                            {file.size ? ` · ${bytes(file.size)}` : ''}
                        </div>
                    </div>
                    {file.downloadUrl ? (
                        <a href={file.downloadUrl} className="shrink-0 rounded-full p-1.5 text-muted hover:bg-surface-2 hover:text-fg" aria-label="Baixar arquivo original" title="Baixar o original">
                            <Download className="size-4" />
                        </a>
                    ) : null}
                </div>
                {file.problem ? <p className="text-xs text-danger">{file.problem}</p> : null}
                {file.analyses.map((a) => (
                    <Reading key={a.id} analysis={a} />
                ))}
                {file.analyses.length === 0 && file.kind !== 'audio' ? <p className="text-xs text-faint">Sem leitura do agente para este arquivo.</p> : null}
            </div>
        </Card>
    );
}

function Reading({ analysis }: { analysis: Analysis }) {
    const entries = Object.entries(analysis.fields ?? {});
    const kind = [analysis.classification, analysis.subtype].filter(Boolean).join(' · ');
    return (
        <div className="rounded-xl border border-line bg-surface-2/50 p-3 text-xs">
            <div className="mb-1.5 flex flex-wrap items-center gap-1.5">
                <span className="font-semibold">O que o agente leu{analysis.page > 1 ? ` (página ${analysis.page})` : ''}</span>
                {kind ? <Badge>{kind}</Badge> : null}
                {analysis.confidence !== null ? <span className="text-faint">{Math.round(analysis.confidence * 100)}%</span> : null}
                {analysis.appliedAt ? <Badge tone="success">guardado</Badge> : null}
            </div>
            {entries.length > 0 ? (
                <dl className="space-y-1">
                    {entries.map(([k, v]) => (
                        <div key={k} className="flex gap-2">
                            <dt className="w-2/5 shrink-0 text-faint">{k.replaceAll('_', ' ')}</dt>
                            <dd className="min-w-0 break-words">{readValue(v)}</dd>
                        </div>
                    ))}
                </dl>
            ) : (
                <p className="text-faint">Nenhum campo lido.</p>
            )}
            {analysis.problems.length > 0 ? (
                <ul className="mt-2 list-disc space-y-0.5 pl-4 text-danger">
                    {analysis.problems.map((p) => (
                        <li key={p}>{p}</li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

function readValue(v: unknown): string {
    const raw = v !== null && typeof v === 'object' && 'value' in (v as object) ? (v as { value: unknown }).value : v;
    if (raw === null || raw === undefined || raw === '') return '—';
    return typeof raw === 'object' ? JSON.stringify(raw) : String(raw);
}

function Messages({ messages }: { messages: Props['messages'] }) {
    if (messages.length === 0) return <Empty>Sem mensagens.</Empty>;
    return (
        <div className="mx-auto max-w-2xl space-y-2">
            {messages.map((m) => (
                <div key={m.id} className={cn('flex', m.direction === 'in' ? 'justify-start' : 'justify-end')}>
                    <div className={cn('max-w-[80%] rounded-2xl px-3.5 py-2 text-sm', m.direction === 'in' ? 'bg-surface-2' : 'bg-accent/10')}>
                        {m.image ? <img src={m.image} alt="" className="mb-1 max-h-64 rounded-lg" /> : null}
                        {m.text ? <p className="break-words whitespace-pre-wrap">{m.text}</p> : null}
                        <div className="mt-1 text-[10px] text-faint">
                            {m.direction === 'in' ? 'Cliente' : 'Agente'} · {dateTime(m.at)}
                        </div>
                    </div>
                </div>
            ))}
        </div>
    );
}

function History({ history }: { history: Props['history'] }) {
    if (history.length === 0) return <Empty>Nenhuma mudança registrada.</Empty>;
    return (
        <Table head={['Quando', 'Dado', 'Era', 'Passou a ser', 'Origem', 'Motivo']}>
            {history.map((e) => (
                <tr key={e.id} className={cn(!e.accepted && 'opacity-60')}>
                    <Td className="whitespace-nowrap text-muted">{dateTime(e.at)}</Td>
                    <Td className="font-medium">{e.label}</Td>
                    <Td className="max-w-56 break-words text-muted">{e.before ?? '—'}</Td>
                    <Td className="max-w-56 break-words">
                        {e.after ?? '—'} {!e.accepted ? <Badge tone="warning">recusado</Badge> : null}
                    </Td>
                    <Td className="text-muted">{[e.origin, e.actor].filter(Boolean).join(' · ')}</Td>
                    <Td className="max-w-64 text-muted">{e.reason}</Td>
                </tr>
            ))}
        </Table>
    );
}
