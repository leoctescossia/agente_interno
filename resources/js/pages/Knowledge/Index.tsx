import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Archive, BadgeCheck, BookOpen, FilePlus2 } from 'lucide-react';
import { useState } from 'react';
import { Dialog } from '@/components/Dialog';
import { Empty, Json } from '@/components/data';
import { Badge, Button, Field, Input, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime } from '@/lib/format';

interface Version {
    id: string;
    version: number;
    status: string;
    chunks: number;
    embeddingModel: string | null;
    createdBy: string | null;
    approvedBy: string | null;
    approvedAt: string | null;
    error: string | null;
    content: string;
    createdAt: string | null;
}

interface Props {
    documents: { id: string; title: string; category: string; status: string; versions: number; updatedAt: string | null }[];
    selected: { id: string; title: string; category: string; status: string; versions: Version[] } | null;
    maxChars: number;
    canEdit: boolean;
}

const TONE: Record<string, 'success' | 'accent' | 'warning' | 'danger' | 'neutral'> = {
    approved: 'success',
    indexed: 'accent',
    indexing: 'warning',
    failed: 'danger',
};

export default function KnowledgeIndex({ documents, selected, maxChars, canEdit }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/conhecimento`;
    const [editor, setEditor] = useState<'new' | 'version' | null>(null);
    const [viewing, setViewing] = useState<Version | null>(null);

    return (
        <AppLayout title="Base de conhecimento">
            <div className="flex h-full min-h-0">
                <aside className="flex w-80 shrink-0 flex-col border-r border-line">
                    <div className="flex items-center justify-between px-4 pt-4 pb-2">
                        <h1 className="text-base font-semibold">Base de conhecimento</h1>
                        {canEdit ? (
                            <Button size="sm" onClick={() => setEditor('new')}>
                                <FilePlus2 className="size-4" /> Novo
                            </Button>
                        ) : null}
                    </div>
                    <p className="px-4 pb-3 text-xs text-muted">Usada pelo nó Base de conhecimento e pela ferramenta dos agentes. Só versões aprovadas são consultadas.</p>
                    <ul className="scroll-thin flex-1 overflow-y-auto px-2 pb-3">
                        {documents.map((d) => (
                            <li key={d.id}>
                                <Link href={`${base}/${d.id}`} className={cn('block rounded-2xl px-3 py-2.5', selected?.id === d.id ? 'bg-surface-3' : 'hover:bg-surface-2')}>
                                    <div className="truncate text-sm font-medium">{d.title}</div>
                                    <div className="mt-1 flex items-center gap-2 text-xs text-muted">
                                        <Badge>{d.category}</Badge>
                                        <Badge tone={TONE[d.status] ?? 'neutral'}>{d.status}</Badge>
                                        <span className="ml-auto text-faint">{d.versions} versão(ões)</span>
                                    </div>
                                </Link>
                            </li>
                        ))}
                        {documents.length === 0 ? <li className="px-3 py-6 text-center text-sm text-muted">Nenhum documento.</li> : null}
                    </ul>
                </aside>

                <section className="scroll-thin min-w-0 flex-1 overflow-y-auto p-6">
                    {selected ? (
                        <>
                            <div className="mb-5 flex items-start gap-3">
                                <span className="flex size-10 items-center justify-center rounded-2xl bg-surface-2">
                                    <BookOpen className="size-5 text-muted" />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <h2 className="text-lg font-semibold">{selected.title}</h2>
                                    <div className="text-xs text-muted">
                                        {selected.category} · {selected.status}
                                    </div>
                                </div>
                                {canEdit ? (
                                    <Button variant="secondary" size="sm" onClick={() => setEditor('version')}>
                                        <FilePlus2 className="size-4" /> Nova versão
                                    </Button>
                                ) : null}
                            </div>
                            <div className="space-y-3">
                                {selected.versions.map((v) => (
                                    <div key={v.id} className="rounded-3xl border border-line p-4">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-semibold">v{v.version}</span>
                                            <Badge tone={TONE[v.status] ?? 'neutral'}>{v.status}</Badge>
                                            <span className="text-xs text-muted">
                                                {v.chunks} trechos · {v.embeddingModel ?? '—'} · por {v.createdBy ?? '—'} em {dateTime(v.createdAt)}
                                                {v.approvedBy ? ` · aprovada por ${v.approvedBy}` : ''}
                                            </span>
                                            <div className="ml-auto flex gap-2">
                                                <Button variant="ghost" size="sm" onClick={() => setViewing(v)}>
                                                    Conteúdo
                                                </Button>
                                                {canEdit && v.status === 'indexed' ? (
                                                    <Button size="sm" onClick={() => router.post(`${base}/versoes/${v.id}/aprovar`, {}, { preserveScroll: true })}>
                                                        <BadgeCheck className="size-4" /> Aprovar
                                                    </Button>
                                                ) : null}
                                                {canEdit && v.status === 'approved' ? (
                                                    <Button
                                                        variant="secondary"
                                                        size="sm"
                                                        onClick={() => confirm('A versão deixa de ser consultada. Continuar?') && router.post(`${base}/versoes/${v.id}/aposentar`, {}, { preserveScroll: true })}
                                                    >
                                                        <Archive className="size-4" /> Aposentar
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </div>
                                        {v.status === 'indexing' ? <p className="mt-2 text-xs text-warning">Indexando… atualize a página em alguns segundos.</p> : null}
                                        {v.error ? <p className="mt-2 text-xs text-danger">{v.error}</p> : null}
                                    </div>
                                ))}
                            </div>
                        </>
                    ) : (
                        <Empty>Escolha um documento ou cadastre um novo. O texto é dividido em trechos e indexado; passa a ser consultado depois de aprovado.</Empty>
                    )}
                </section>
            </div>

            <DocumentDialog
                key={`${editor}-${selected?.id ?? ''}`}
                open={editor !== null}
                onClose={() => setEditor(null)}
                base={base}
                maxChars={maxChars}
                document={editor === 'version' && selected ? { id: selected.id, title: selected.title, category: selected.category, content: selected.versions[0]?.content ?? '' } : null}
            />
            <Dialog open={viewing !== null} onOpenChange={(o) => !o && setViewing(null)} title={viewing ? `v${viewing.version}` : ''} className="max-w-3xl">
                {viewing ? <Json value={viewing.content} className="max-h-[60vh] font-sans text-sm" /> : null}
            </Dialog>
        </AppLayout>
    );
}

function DocumentDialog({ open, onClose, base, maxChars, document }: { open: boolean; onClose: () => void; base: string; maxChars: number; document: { id: string; title: string; category: string; content: string } | null }) {
    const form = useForm({ document_id: document?.id ?? '', title: document?.title ?? '', category: document?.category ?? 'faq', content: document?.content ?? '' });
    return (
        <Dialog
            open={open}
            onOpenChange={(o) => !o && onClose()}
            title={document ? 'Nova versão' : 'Novo documento'}
            description="Markdown. O texto é dividido em trechos e indexado (embeddings); aprove depois que a indexação terminar."
            className="max-w-3xl"
        >
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ ...d, document_id: d.document_id || null }));
                    form.post(base, { onSuccess: () => { form.reset(); onClose(); } });
                }}
            >
                <div className="grid gap-4 sm:grid-cols-[1fr_200px]">
                    <Field label="Título" error={form.errors.title}>
                        <Input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} />
                    </Field>
                    <Field label="Categoria" error={form.errors.category} hint="ex.: faq, playbook:objecoes">
                        <Input value={form.data.category} onChange={(e) => form.setData('category', e.target.value)} />
                    </Field>
                </div>
                <Field label={`Conteúdo (${form.data.content.length}/${maxChars})`} error={form.errors.content}>
                    <Textarea rows={16} className="font-mono text-xs" value={form.data.content} onChange={(e) => form.setData('content', e.target.value)} />
                </Field>
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Cadastrar e indexar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}
