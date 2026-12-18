import { Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, Archive, BadgeCheck, BookOpen, CheckCircle2, FilePlus2, FileText, Files, Folder, FolderPlus, Inbox, Library, Loader2, Pencil, Search, Tag, Trash2, X } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Dialog } from '@/components/Dialog';
import { Empty, Json } from '@/components/data';
import { Switch } from '@/components/Switch';
import { Badge, Button, Field, Input, Segmented, Select, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime } from '@/lib/format';
import { postForm } from '@/lib/http';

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
    source: { name: string; mime: string; meta: { paginas?: number; lidas?: number; metodo?: string; modelo?: string | null; mascarar?: boolean; custo_micros?: number } | null } | null;
}

interface DocumentRow {
    id: string;
    title: string;
    category: string;
    status: string;
    folderId: string | null;
    tags: string[];
    versions: number;
    updatedAt: string | null;
}

interface FolderRow {
    id: string;
    name: string;
    parentId: string | null;
}

/** Pastas em ordem de árvore, com a profundidade e o caminho ("Faturas / Cemig"). */
function flattenFolders(folders: FolderRow[]): { folder: FolderRow; depth: number; path: string }[] {
    const out: { folder: FolderRow; depth: number; path: string }[] = [];
    const walk = (parentId: string | null, depth: number, prefix: string) => {
        for (const f of folders.filter((x) => x.parentId === parentId)) {
            const path = prefix ? `${prefix} / ${f.name}` : f.name;
            out.push({ folder: f, depth, path });
            if (depth < 6) walk(f.id, depth + 1, path);
        }
    };
    walk(null, 0, '');
    return out;
}

/** Ids da pasta e de todas as subpastas. */
function descendants(folders: FolderRow[], id: string): Set<string> {
    const ids = new Set([id]);
    let grew = true;
    while (grew) {
        grew = false;
        for (const f of folders) {
            if (f.parentId && ids.has(f.parentId) && !ids.has(f.id)) {
                ids.add(f.id);
                grew = true;
            }
        }
    }
    return ids;
}

/** Etiquetas: minúsculas, sem repetir (mesma regra do servidor). */
function parseTags(value: string): string[] {
    return [...new Set(value.split(',').map((t) => t.trim().toLowerCase().replace(/\s+/g, ' ')).filter(Boolean))].slice(0, 20);
}

function FolderSelect({ folders, value, onChange, disabled }: { folders: FolderRow[]; value: string; onChange: (v: string) => void; disabled?: boolean }) {
    return (
        <Select value={value} onChange={(e) => onChange(e.target.value)} disabled={disabled}>
            <option value="">Sem pasta</option>
            {flattenFolders(folders).map(({ folder, depth }) => (
                <option key={folder.id} value={folder.id}>
                    {`${'\u00a0\u00a0'.repeat(depth)}${depth > 0 ? '└ ' : ''}${folder.name}`}
                </option>
            ))}
        </Select>
    );
}

function TagsInput({ value, onChange, suggestions, disabled }: { value: string; onChange: (v: string) => void; suggestions: string[]; disabled?: boolean }) {
    const current = parseTags(value);
    const missing = suggestions.filter((t) => !current.includes(t)).slice(0, 12);
    return (
        <div className="space-y-1.5">
            <Input value={value} onChange={(e) => onChange(e.target.value)} placeholder="ex.: cemig, residencial, 2026" disabled={disabled} />
            {missing.length > 0 && !disabled ? (
                <div className="flex flex-wrap gap-1">
                    {missing.map((t) => (
                        <button
                            key={t}
                            type="button"
                            className="rounded-full border border-line px-2 py-0.5 text-[11px] text-muted hover:bg-surface-2"
                            onClick={() => onChange([...current, t].join(', '))}
                        >
                            + {t}
                        </button>
                    ))}
                </div>
            ) : null}
        </div>
    );
}

interface FileOptions {
    readerModels: { id: string; label: string }[];
    readerModelId: string | null;
    maxFileMb: number;
    maxFilePages: number;
    maxBatchFiles: number;
}

const METHOD: Record<string, string> = { texto_do_pdf: 'texto do PDF', leitura_por_modelo: 'lido pelo modelo', misto: 'texto do PDF + modelo' };

/** Categorias sugeridas (livres: letras minúsculas, números e _, com subcategoria opcional após ":"). */
/** Mesma regra do servidor: "Prompts da Ane" → "prompts_da_ane". */
function normalizeCategory(value: string): string {
    return value
        .trim()
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .split(':')
        .slice(0, 2)
        .map((p) => p.replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, ''))
        .filter(Boolean)
        .join(':');
}

function CategoryHint({ value }: { value: string }) {
    const normalized = normalizeCategory(value);
    if (!value.trim()) return <span className="text-danger">Informe a categoria.</span>;
    return normalized !== value ? (
        <span>
            Será salva como <code className="font-mono">{normalized}</code>
        </span>
    ) : (
        <span>ex.: informativo, prompt, fatura_energia</span>
    );
}

const CATEGORIES = ['faq', 'informativo', 'prompt', 'fatura_energia', 'documento_identidade', 'playbook:objecoes'];

interface Props extends FileOptions {
    documents: DocumentRow[];
    selected: { id: string; title: string; category: string; status: string; folderId: string | null; tags: string[]; versions: Version[] } | null;
    folders: FolderRow[];
    tagsInUse: string[];
    maxChars: number;
    canEdit: boolean;
}

const TONE: Record<string, 'success' | 'accent' | 'warning' | 'danger' | 'neutral'> = {
    approved: 'success',
    indexed: 'accent',
    indexing: 'warning',
    extracting: 'warning',
    failed: 'danger',
};

export default function KnowledgeIndex({ documents, selected, maxChars, canEdit, folders, tagsInUse, ...fileOptions }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/conhecimento`;
    const [editor, setEditor] = useState<'new' | 'version' | null>(null);
    const [folderFilter, setFolderFilter] = useState<'all' | 'none' | string>('all');
    const [tagFilter, setTagFilter] = useState<string[]>([]);
    const [query, setQuery] = useState('');
    const tree = useMemo(() => flattenFolders(folders), [folders]);
    const visible = useMemo(() => {
        const inFolder = folderFilter === 'all' || folderFilter === 'none' ? null : descendants(folders, folderFilter);
        const q = query.trim().toLowerCase();
        return documents.filter(
            (d) =>
                (folderFilter === 'all' || (folderFilter === 'none' ? d.folderId === null : d.folderId !== null && inFolder!.has(d.folderId))) &&
                tagFilter.every((t) => d.tags.includes(t)) &&
                (!q || d.title.toLowerCase().includes(q) || d.category.includes(q)),
        );
    }, [documents, folders, folderFilter, tagFilter, query]);
    const countIn = (id: string) => {
        const ids = descendants(folders, id);
        return documents.filter((d) => d.folderId !== null && ids.has(d.folderId)).length;
    };
    const defaultFolder = folderFilter !== 'all' && folderFilter !== 'none' ? folderFilter : '';
    const newFolder = (parentId: string | null) => {
        const name = window.prompt(parentId ? 'Nome da subpasta' : 'Nome da pasta');
        if (name?.trim()) router.post(`${base}/pastas`, { name: name.trim(), parent_id: parentId }, { preserveScroll: true, preserveState: true });
    };
    const renameFolder = (f: FolderRow) => {
        const name = window.prompt('Novo nome da pasta', f.name);
        if (name?.trim() && name.trim() !== f.name) router.put(`${base}/pastas/${f.id}`, { name: name.trim(), parent_id: f.parentId }, { preserveScroll: true, preserveState: true });
    };
    const deleteFolder = (f: FolderRow) => {
        if (!window.confirm(`Apagar a pasta “${f.name}”? Só dá para apagar pasta vazia.`)) return;
        router.delete(`${base}/pastas/${f.id}`, { preserveScroll: true, preserveState: true, onSuccess: () => folderFilter === f.id && setFolderFilter('all') });
    };
    const [batchOpen, setBatchOpen] = useState(false);
    const [viewing, setViewing] = useState<Version | null>(null);
    // Enquanto um arquivo é lido ou uma versão é indexada, atualiza a cada 3 s.
    const busy = selected?.versions.some((v) => v.status === 'extracting' || v.status === 'indexing') ?? false;
    useEffect(() => {
        if (!busy) return;
        const timer = window.setInterval(() => router.reload({ only: ['selected', 'documents'] }), 3000);
        return () => window.clearInterval(timer);
    }, [busy]);

    return (
        <AppLayout title="Base de conhecimento">
            <div className="flex h-full min-h-0">
                <aside className="flex w-80 shrink-0 flex-col border-r border-line">
                    <div className="flex items-center justify-between px-4 pt-4 pb-2">
                        <h1 className="text-base font-semibold">Base de conhecimento</h1>
                        {canEdit ? (
                            <div className="flex gap-1.5">
                                <Button variant="secondary" size="sm" onClick={() => setBatchOpen(true)} title="Vários arquivos de uma vez">
                                    <Files className="size-4" /> Lote
                                </Button>
                                <Button size="sm" onClick={() => setEditor('new')}>
                                    <FilePlus2 className="size-4" /> Novo
                                </Button>
                            </div>
                        ) : null}
                    </div>
                    <div className="scroll-thin flex-1 overflow-y-auto px-2 pb-3">
                        <div className="px-2 pb-2">
                            <div className="flex h-8 items-center gap-2 rounded-xl bg-surface-2 px-2.5 text-sm">
                                <Search className="size-3.5 text-faint" />
                                <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Buscar por título" className="min-w-0 flex-1 bg-transparent outline-none placeholder:text-faint" />
                            </div>
                        </div>

                        <div className="flex items-center justify-between px-3 pt-1 pb-1">
                            <span className="text-[11px] font-medium tracking-wide text-faint uppercase">Pastas</span>
                            {canEdit ? (
                                <button type="button" title="Nova pasta" aria-label="Nova pasta" onClick={() => newFolder(null)} className="rounded-lg p-1 text-muted hover:bg-surface-2">
                                    <FolderPlus className="size-3.5" />
                                </button>
                            ) : null}
                        </div>
                        <ul className="mb-2 space-y-0.5">
                            <FolderItem icon={<Library className="size-4" />} label="Todos" count={documents.length} active={folderFilter === 'all'} onClick={() => setFolderFilter('all')} />
                            <FolderItem
                                icon={<Inbox className="size-4" />}
                                label="Sem pasta"
                                count={documents.filter((d) => d.folderId === null).length}
                                active={folderFilter === 'none'}
                                onClick={() => setFolderFilter('none')}
                            />
                            {tree.map(({ folder, depth }) => (
                                <FolderItem
                                    key={folder.id}
                                    icon={<Folder className="size-4" />}
                                    label={folder.name}
                                    depth={depth}
                                    count={countIn(folder.id)}
                                    active={folderFilter === folder.id}
                                    onClick={() => setFolderFilter(folder.id)}
                                    actions={
                                        canEdit ? (
                                            <>
                                                <button type="button" title="Nova subpasta" aria-label="Nova subpasta" onClick={() => newFolder(folder.id)}>
                                                    <FolderPlus className="size-3.5" />
                                                </button>
                                                <button type="button" title="Renomear" aria-label="Renomear pasta" onClick={() => renameFolder(folder)}>
                                                    <Pencil className="size-3.5" />
                                                </button>
                                                <button type="button" title="Apagar (vazia)" aria-label="Apagar pasta" onClick={() => deleteFolder(folder)}>
                                                    <Trash2 className="size-3.5" />
                                                </button>
                                            </>
                                        ) : null
                                    }
                                />
                            ))}
                        </ul>

                        {tagsInUse.length > 0 ? (
                            <div className="px-3 pb-3">
                                <div className="flex items-center justify-between pb-1.5">
                                    <span className="text-[11px] font-medium tracking-wide text-faint uppercase">Etiquetas</span>
                                    {tagFilter.length > 0 ? (
                                        <button type="button" className="text-[11px] text-accent hover:underline" onClick={() => setTagFilter([])}>
                                            limpar
                                        </button>
                                    ) : null}
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    {tagsInUse.map((t) => {
                                        const on = tagFilter.includes(t);
                                        return (
                                            <button
                                                key={t}
                                                type="button"
                                                aria-pressed={on}
                                                onClick={() => setTagFilter((cur) => (on ? cur.filter((x) => x !== t) : [...cur, t]))}
                                                className={cn('rounded-full border px-2 py-0.5 text-[11px]', on ? 'border-accent bg-accent/10 text-accent' : 'border-line text-muted hover:bg-surface-2')}
                                            >
                                                {t}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        ) : null}

                        <div className="px-3 pb-1 text-[11px] font-medium tracking-wide text-faint uppercase">Documentos ({visible.length})</div>
                        <ul>
                            {visible.map((d) => (
                                <li key={d.id}>
                                    <Link
                                        href={`${base}/${d.id}`}
                                        preserveState
                                        preserveScroll
                                        className={cn('block rounded-2xl px-3 py-2.5', selected?.id === d.id ? 'bg-surface-3' : 'hover:bg-surface-2')}
                                    >
                                        <div className="truncate text-sm font-medium">{d.title}</div>
                                        <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted">
                                            <Badge>{d.category}</Badge>
                                            <Badge tone={TONE[d.status] ?? 'neutral'}>{d.status}</Badge>
                                            {d.tags.slice(0, 3).map((t) => (
                                                <span key={t} className="inline-flex items-center gap-0.5 text-[11px] text-faint">
                                                    <Tag className="size-3" />
                                                    {t}
                                                </span>
                                            ))}
                                            <span className="ml-auto text-faint">{d.versions} v.</span>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                            {visible.length === 0 ? <li className="px-3 py-6 text-center text-sm text-muted">{documents.length === 0 ? 'Nenhum documento.' : 'Nada com esses filtros.'}</li> : null}
                        </ul>
                        <p className="px-3 pt-3 text-[11px] text-faint">Só versões aprovadas são consultadas pelos agentes. Pastas organizam o painel; etiquetas também filtram a busca dos agentes.</p>
                    </div>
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
                            <DocumentOrganizer key={selected.id} base={base} document={selected} folders={folders} tagsInUse={tagsInUse} canEdit={canEdit} />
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
                                        {v.source ? (
                                            <p className="mt-2 flex flex-wrap items-center gap-1.5 text-xs text-muted">
                                                <FileText className="size-3.5" />
                                                {canEdit ? (
                                                    <a href={`${base}/versoes/${v.id}/arquivo`} target="_blank" rel="noreferrer" className="text-accent hover:underline">
                                                        {v.source.name}
                                                    </a>
                                                ) : (
                                                    <span>{v.source.name}</span>
                                                )}
                                                {v.source.meta?.paginas ? <span>· {v.source.meta.paginas} pág.{v.source.meta.lidas && v.source.meta.lidas < v.source.meta.paginas ? ` (lidas ${v.source.meta.lidas})` : ''}</span> : null}
                                                {v.source.meta?.metodo ? <span>· {METHOD[v.source.meta.metodo] ?? v.source.meta.metodo}{v.source.meta.modelo ? ` (${v.source.meta.modelo})` : ''}</span> : null}
                                                {v.source.meta?.mascarar ? <Badge tone="accent">dados pessoais mascarados</Badge> : null}
                                            </p>
                                        ) : null}
                                        {v.status === 'extracting' ? (
                                            <p className="mt-2 flex items-center gap-1.5 text-xs text-warning">
                                                <Loader2 className="size-3.5 animate-spin" /> Lendo o arquivo… (PDF escaneado e imagens passam pelo modelo: pode levar alguns minutos)
                                            </p>
                                        ) : null}
                                        {v.status === 'indexing' ? (
                                            <p className="mt-2 flex items-center gap-1.5 text-xs text-warning">
                                                <Loader2 className="size-3.5 animate-spin" /> Indexando…
                                            </p>
                                        ) : null}
                                        {v.status === 'indexed' && v.source ? <p className="mt-2 text-xs text-muted">Confira o texto lido em “Conteúdo” antes de aprovar.</p> : null}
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
                fileOptions={fileOptions}
                folders={folders}
                tagsInUse={tagsInUse}
                defaultFolder={defaultFolder}
                document={editor === 'version' && selected ? { id: selected.id, title: selected.title, category: selected.category, content: selected.versions[0]?.content ?? '' } : null}
            />
            <BatchDialog
                key={`lote-${defaultFolder}`}
                open={batchOpen}
                onClose={() => setBatchOpen(false)}
                base={base}
                fileOptions={fileOptions}
                folders={folders}
                tagsInUse={tagsInUse}
                defaultFolder={defaultFolder}
            />
            <Dialog open={viewing !== null} onOpenChange={(o) => !o && setViewing(null)} title={viewing ? `v${viewing.version}` : ''} className="max-w-3xl">
                {viewing ? <Json value={viewing.content} className="max-h-[60vh] font-sans text-sm" /> : null}
            </Dialog>
        </AppLayout>
    );
}

function DocumentDialog({
    open,
    onClose,
    base,
    maxChars,
    fileOptions,
    folders,
    tagsInUse,
    defaultFolder,
    document,
}: {
    open: boolean;
    onClose: () => void;
    base: string;
    maxChars: number;
    fileOptions: FileOptions;
    folders: FolderRow[];
    tagsInUse: string[];
    defaultFolder: string;
    document: { id: string; title: string; category: string; content: string } | null;
}) {
    const [mode, setMode] = useState<'texto' | 'arquivo'>('texto');
    const form = useForm<{
        document_id: string;
        title: string;
        category: string;
        content: string;
        file: File | null;
        reader_model_id: string;
        mask: boolean;
        folder_id: string;
        tags: string;
    }>({
        folder_id: defaultFolder,
        tags: '',
        document_id: document?.id ?? '',
        title: document?.title ?? '',
        category: document?.category ?? 'faq',
        content: document?.content ?? '',
        file: null,
        reader_model_id: fileOptions.readerModelId ?? fileOptions.readerModels[0]?.id ?? '',
        mask: true,
    });
    const isImage = form.data.file !== null && form.data.file.type.startsWith('image/');
    return (
        <Dialog
            open={open}
            onOpenChange={(o) => !o && onClose()}
            title={document ? 'Nova versão' : 'Novo documento'}
            description="O conteúdo é dividido em trechos e indexado; os agentes consultam depois que você aprovar."
            className="max-w-3xl"
        >
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) =>
                        mode === 'arquivo'
                            ? {
                                  document_id: d.document_id || null,
                                  title: d.title,
                                  category: d.category,
                                  file: d.file,
                                  reader_model_id: d.reader_model_id || null,
                                  mask: d.mask ? 1 : 0,
                                  folder_id: d.folder_id || null,
                                  tags: d.tags,
                              }
                            : { document_id: d.document_id || null, title: d.title, category: d.category, content: d.content, folder_id: d.folder_id || null, tags: d.tags },
                    );
                    form.post(base, {
                        forceFormData: mode === 'arquivo',
                        onSuccess: () => {
                            form.reset();
                            onClose();
                        },
                    });
                }}
            >
                <Segmented
                    value={mode}
                    onChange={setMode}
                    options={[
                        { value: 'texto', label: 'Texto' },
                        { value: 'arquivo', label: 'Arquivo (PDF ou imagem)' },
                    ]}
                />
                <div className="grid gap-4 sm:grid-cols-[1fr_220px]">
                    <Field label="Título" error={form.errors.title}>
                        <Input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} />
                    </Field>
                    <Field label="Categoria" error={form.errors.category} hint={<CategoryHint value={form.data.category} />}>
                        <Input list="kb-categories" value={form.data.category} onChange={(e) => form.setData('category', e.target.value)} />
                        <datalist id="kb-categories">
                            {CATEGORIES.map((c) => (
                                <option key={c} value={c} />
                            ))}
                        </datalist>
                    </Field>
                </div>
                {!document ? (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Pasta">
                            <FolderSelect folders={folders} value={form.data.folder_id} onChange={(v) => form.setData('folder_id', v)} />
                        </Field>
                        <Field label="Etiquetas" hint="Separadas por vírgula.">
                            <TagsInput value={form.data.tags} onChange={(v) => form.setData('tags', v)} suggestions={tagsInUse} />
                        </Field>
                    </div>
                ) : null}
                {mode === 'texto' ? (
                    <Field label={`Conteúdo em Markdown (${form.data.content.length}/${maxChars})`} error={form.errors.content}>
                        <Textarea rows={16} className="font-mono text-xs" value={form.data.content} onChange={(e) => form.setData('content', e.target.value)} />
                    </Field>
                ) : (
                    <div className="space-y-4">
                        <Field
                            label="Arquivo"
                            error={form.errors.file}
                            hint={`PDF ou imagem (JPG, PNG, WEBP, HEIC), até ${fileOptions.maxFileMb} MB. Do PDF, até ${fileOptions.maxFilePages} páginas.`}
                        >
                            <Input
                                type="file"
                                accept="application/pdf,image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif"
                                onChange={(e) => {
                                    const file = e.target.files?.[0] ?? null;
                                    form.setData((d) => ({ ...d, file, title: d.title || (file ? file.name.replace(/\.[^.]+$/, '') : '') }));
                                }}
                            />
                        </Field>
                        <Field
                            label="Modelo que lê imagens"
                            error={form.errors.reader_model_id}
                            hint="Usado em imagens, páginas escaneadas e quando os dados pessoais são mascarados. PDF com texto e sem máscara não usa modelo."
                        >
                            <Select value={form.data.reader_model_id} onChange={(e) => form.setData('reader_model_id', e.target.value)}>
                                {fileOptions.readerModels.length === 0 ? <option value="">Nenhum modelo com leitura de imagem habilitado</option> : null}
                                {fileOptions.readerModels.map((m) => (
                                    <option key={m.id} value={m.id}>
                                        {m.label}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <div className="flex items-start gap-3 rounded-2xl bg-surface-2 p-3">
                            <Switch checked={form.data.mask} onChange={(v) => form.setData('mask', v)} label="Mascarar dados pessoais" />
                            <div className="text-sm">
                                <p className="font-medium">Mascarar dados pessoais</p>
                                <p className="text-xs text-muted">
                                    Nomes, CPF, RG, endereço, telefone e números de documento viram marcadores ([NOME], [CPF]…), mantendo o formato e o layout. Recomendado
                                    para faturas e documentos de identidade de pessoas reais: o que está na base pode ser repetido pelos agentes a qualquer cliente.
                                </p>
                            </div>
                        </div>
                        {isImage && fileOptions.readerModels.length === 0 ? <p className="text-xs text-danger">Para ler imagens, habilite um modelo com “Imagens” em Provedores e modelos.</p> : null}
                    </div>
                )}
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing || (mode === 'arquivo' && !form.data.file)}>
                        {mode === 'arquivo' ? 'Enviar, ler e indexar' : 'Cadastrar e indexar'}
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

interface BatchItem {
    file: File;
    title: string;
    status: 'pendente' | 'enviando' | 'enviado' | 'erro';
    message?: string;
    documentId?: string;
}

const ACCEPT = 'application/pdf,image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif';

/** Envio em lote: um arquivo por requisição; cada arquivo vira um documento (título do nome do arquivo, editável). */
function BatchDialog({
    open,
    onClose,
    base,
    fileOptions,
    folders,
    tagsInUse,
    defaultFolder,
}: {
    open: boolean;
    onClose: () => void;
    base: string;
    fileOptions: FileOptions;
    folders: FolderRow[];
    tagsInUse: string[];
    defaultFolder: string;
}) {
    const [folderId, setFolderId] = useState(defaultFolder);
    const [tags, setTags] = useState('');
    const [items, setItems] = useState<BatchItem[]>([]);
    const [category, setCategory] = useState('informativo');
    const [modelId, setModelId] = useState(fileOptions.readerModelId ?? fileOptions.readerModels[0]?.id ?? '');
    const [mask, setMask] = useState(true);
    const [running, setRunning] = useState(false);
    const maxBytes = fileOptions.maxFileMb * 1024 * 1024;
    const done = items.length > 0 && items.every((i) => i.status === 'enviado' || i.status === 'erro');
    const sent = items.filter((i) => i.status === 'enviado').length;

    const add = (files: FileList | null) => {
        const list = Array.from(files ?? []);
        setItems((cur) =>
            [
                ...cur,
                ...list.map((file): BatchItem => {
                    const tooBig = file.size > maxBytes;
                    return {
                        file,
                        title: file.name.replace(/\.[^.]+$/, '').replace(/[_\s]+/g, ' ').trim(),
                        status: tooBig ? 'erro' : 'pendente',
                        message: tooBig ? `maior que ${fileOptions.maxFileMb} MB` : undefined,
                    };
                }),
            ].slice(0, fileOptions.maxBatchFiles),
        );
    };
    const update = (index: number, patch: Partial<BatchItem>) => setItems((cur) => cur.map((item, i) => (i === index ? { ...item, ...patch } : item)));

    const retryFailed = () => setItems((cur) => cur.map((i) => (i.status === 'erro' && i.file.size <= maxBytes ? { ...i, status: 'pendente', message: undefined } : i)));
    const failed = items.filter((i) => i.status === 'erro' && i.file.size <= maxBytes).length;

    const run = async () => {
        setRunning(true);
        for (const [index, item] of items.entries()) {
            if (item.status !== 'pendente') continue;
            update(index, { status: 'enviando' });
            const body = new FormData();
            body.append('file', item.file);
            body.append('title', item.title);
            body.append('category', normalizeCategory(category));
            if (modelId) body.append('reader_model_id', modelId);
            body.append('mask', mask ? '1' : '0');
            if (folderId) body.append('folder_id', folderId);
            body.append('tags', tags);
            const { ok, data } = await postForm<{ documentId?: string; message?: string; errors?: Record<string, string[]> }>(`${base}/lote`, body);
            update(index, ok ? { status: 'enviado', documentId: data.documentId } : { status: 'erro', message: Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'falhou' });
        }
        setRunning(false);
        router.reload({ only: ['documents', 'tagsInUse'] });
    };

    const close = () => {
        if (running) return;
        setItems([]);
        onClose();
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => !o && close()}
            title="Enviar arquivos em lote"
            description="Cada arquivo vira um documento novo, com as mesmas opções. Depois da leitura e da indexação, confira e aprove cada um."
            className="max-w-3xl"
        >
            <div className="space-y-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Categoria (para todos)" hint={<CategoryHint value={category} />}>
                        <Input list="kb-categories-batch" value={category} onChange={(e) => setCategory(e.target.value)} disabled={running} />
                        <datalist id="kb-categories-batch">
                            {CATEGORIES.map((c) => (
                                <option key={c} value={c} />
                            ))}
                        </datalist>
                    </Field>
                    <Field label="Modelo que lê imagens">
                        <Select value={modelId} onChange={(e) => setModelId(e.target.value)} disabled={running}>
                            {fileOptions.readerModels.length === 0 ? <option value="">Nenhum modelo com leitura de imagem habilitado</option> : null}
                            {fileOptions.readerModels.map((m) => (
                                <option key={m.id} value={m.id}>
                                    {m.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Pasta (para todos)">
                        <FolderSelect folders={folders} value={folderId} onChange={setFolderId} disabled={running} />
                    </Field>
                    <Field label="Etiquetas (para todos)" hint="Separadas por vírgula.">
                        <TagsInput value={tags} onChange={setTags} suggestions={tagsInUse} disabled={running} />
                    </Field>
                </div>
                <div className="flex items-start gap-3 rounded-2xl bg-surface-2 p-3">
                    <Switch checked={mask} onChange={setMask} label="Mascarar dados pessoais" disabled={running} />
                    <div className="text-sm">
                        <p className="font-medium">Mascarar dados pessoais</p>
                        <p className="text-xs text-muted">Recomendado para faturas e documentos de identidade de pessoas reais. Desligue para informativos e prompts da empresa.</p>
                    </div>
                </div>
                <Field
                    label={`Arquivos (${items.length}/${fileOptions.maxBatchFiles})`}
                    hint={`PDF ou imagem, até ${fileOptions.maxFileMb} MB cada. Pode selecionar vários de uma vez ou adicionar em mais de uma escolha.`}
                >
                    <Input
                        type="file"
                        multiple
                        accept={ACCEPT}
                        disabled={running || items.length >= fileOptions.maxBatchFiles}
                        onChange={(e) => {
                            add(e.target.files);
                            e.target.value = '';
                        }}
                    />
                </Field>
                {items.length > 0 ? (
                    <ul className="scroll-thin max-h-72 space-y-1.5 overflow-y-auto">
                        {items.map((item, index) => (
                            <li key={index} className="flex items-center gap-2 rounded-2xl border border-line px-3 py-2">
                                {item.status === 'enviando' ? (
                                    <Loader2 className="size-4 shrink-0 animate-spin text-muted" />
                                ) : item.status === 'enviado' ? (
                                    <CheckCircle2 className="size-4 shrink-0 text-success" />
                                ) : item.status === 'erro' ? (
                                    <AlertTriangle className="size-4 shrink-0 text-danger" />
                                ) : (
                                    <FileText className="size-4 shrink-0 text-muted" />
                                )}
                                <div className="min-w-0 flex-1">
                                    {item.status === 'pendente' && !running ? (
                                        <Input className="h-8 text-sm" value={item.title} onChange={(e) => update(index, { title: e.target.value })} aria-label={`Título de ${item.file.name}`} />
                                    ) : item.documentId ? (
                                        <Link href={`${base}/${item.documentId}`} className="block truncate text-sm text-accent hover:underline">
                                            {item.title}
                                        </Link>
                                    ) : (
                                        <span className="block truncate text-sm">{item.title}</span>
                                    )}
                                    <span className="block truncate text-[11px] text-faint">
                                        {item.file.name} · {(item.file.size / 1024 / 1024).toFixed(1)} MB{item.message ? ` · ${item.message}` : ''}
                                    </span>
                                </div>
                                {!running && item.status !== 'enviado' ? (
                                    <button type="button" aria-label="Tirar da lista" onClick={() => setItems((cur) => cur.filter((_, i) => i !== index))}>
                                        <X className="size-4 text-muted" />
                                    </button>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                ) : null}
                <div className="flex items-center justify-end gap-2">
                    {done ? <span className="mr-auto text-xs text-muted">{`${sent} de ${items.length} enviados. A leitura e a indexação continuam em segundo plano.`}</span> : null}
                    {!running && failed > 0 ? (
                        <Button variant="secondary" onClick={retryFailed}>
                            Tentar de novo os {failed} com erro
                        </Button>
                    ) : null}
                    {done ? (
                        <Button variant="secondary" onClick={close}>
                            Fechar
                        </Button>
                    ) : null}
                    <Button onClick={() => void run()} disabled={running || !normalizeCategory(category) || !items.some((i) => i.status === 'pendente')}>
                        {running ? <Loader2 className="size-4 animate-spin" /> : null}
                        {running ? 'Enviando…' : `Enviar ${items.filter((i) => i.status === 'pendente').length} arquivo(s)`}
                    </Button>
                </div>
            </div>
        </Dialog>
    );
}

function FolderItem({
    icon,
    label,
    count,
    active,
    onClick,
    depth = 0,
    actions,
}: {
    icon: React.ReactNode;
    label: string;
    count: number;
    active: boolean;
    onClick: () => void;
    depth?: number;
    actions?: React.ReactNode;
}) {
    return (
        <li className={cn('group flex items-center rounded-xl text-sm', active ? 'bg-surface-3 font-medium' : 'hover:bg-surface-2')} style={{ paddingLeft: depth * 14 }}>
            <button type="button" onClick={onClick} className="flex min-w-0 flex-1 items-center gap-2 px-3 py-1.5 text-left">
                <span className="text-muted">{icon}</span>
                <span className="truncate">{label}</span>
                <span className="ml-auto text-[11px] text-faint">{count}</span>
            </button>
            {actions ? <span className="hidden items-center gap-1.5 pr-2 text-muted group-hover:flex [&_button:hover]:text-fg">{actions}</span> : null}
        </li>
    );
}

/** Pasta e etiquetas do documento aberto. */
function DocumentOrganizer({
    base,
    document,
    folders,
    tagsInUse,
    canEdit,
}: {
    base: string;
    document: { id: string; folderId: string | null; tags: string[] };
    folders: FolderRow[];
    tagsInUse: string[];
    canEdit: boolean;
}) {
    const [folderId, setFolderId] = useState(document.folderId ?? '');
    const [tags, setTags] = useState(document.tags.join(', '));
    const [saving, setSaving] = useState(false);
    const changed = folderId !== (document.folderId ?? '') || parseTags(tags).join(',') !== document.tags.join(',');
    const path = flattenFolders(folders).find((f) => f.folder.id === document.folderId)?.path;

    if (!canEdit) {
        return (
            <div className="mb-4 flex flex-wrap items-center gap-2 text-xs text-muted">
                <Folder className="size-3.5" /> {path ?? 'Sem pasta'}
                {document.tags.map((t) => (
                    <Badge key={t}>{t}</Badge>
                ))}
            </div>
        );
    }
    return (
        <div className="mb-5 grid gap-3 rounded-3xl border border-line p-4 sm:grid-cols-[220px_1fr_auto] sm:items-start">
            <Field label="Pasta">
                <FolderSelect folders={folders} value={folderId} onChange={setFolderId} />
            </Field>
            <Field label="Etiquetas" hint="Separadas por vírgula. Os agentes podem filtrar a busca por elas.">
                <TagsInput value={tags} onChange={setTags} suggestions={tagsInUse} />
            </Field>
            <div className="sm:pt-6">
                <Button
                    size="sm"
                    disabled={!changed || saving}
                    onClick={() => {
                        setSaving(true);
                        router.put(
                            `${base}/${document.id}/organizar`,
                            { folder_id: folderId || null, tags: parseTags(tags) },
                            { preserveScroll: true, preserveState: true, onFinish: () => setSaving(false) },
                        );
                    }}
                >
                    Salvar
                </Button>
            </div>
        </div>
    );
}
