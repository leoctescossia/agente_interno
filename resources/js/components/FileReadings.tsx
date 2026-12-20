import { CircleCheck, CircleX, ExternalLink, FileText, Image as ImageIcon, Mic } from 'lucide-react';
import { Badge } from '@/components/ui';
import { cn } from '@/lib/cn';

export interface FileReading {
    id: string;
    name: string;
    kind: string;
    status: string;
    problem: string | null;
    transcript: string | null;
    url: string | null;
    pages: {
        page: number;
        status: string;
        type: string | null;
        detail: string;
        confidence: number | null;
        fields: { key: string; label: string; value: string; masked: boolean; confidence: number | null; used: boolean | null }[];
        missing: string[];
        checks: { ok: boolean; text: string }[];
        problems: string[];
        quality: string[];
        impediments: string[];
        reused: boolean;
    }[];
}

const STATUS: Record<string, { label: string; tone: 'neutral' | 'success' | 'danger' | 'warning' }> = {
    analyzed: { label: 'lido', tone: 'success' },
    rejected: { label: 'recusado', tone: 'danger' },
    failed: { label: 'falha na leitura', tone: 'danger' },
    purged: { label: 'arquivo apagado pelo prazo', tone: 'neutral' },
};

const percent = (value: number) => `${Math.round(value * 100)}%`;

/** O que foi lido e conferido em cada arquivo da execução. */
export function FileReadings({ files }: { files: FileReading[] }) {
    return (
        <div className="space-y-3">
            {files.map((file) => {
                const status = STATUS[file.status] ?? { label: 'em análise', tone: 'neutral' as const };
                const Icon = file.kind === 'image' ? ImageIcon : file.kind === 'audio' ? Mic : FileText;
                return (
                    <section key={file.id} className="rounded-3xl border border-line p-4 text-sm">
                        <div className="flex flex-wrap items-center gap-2">
                            <Icon className="size-4 text-muted" />
                            <h3 className="min-w-0 truncate font-semibold">{file.name}</h3>
                            <Badge tone={status.tone}>{status.label}</Badge>
                            {file.url ? (
                                <a href={file.url} target="_blank" rel="noreferrer" className="ml-auto inline-flex items-center gap-1 text-xs text-accent hover:underline">
                                    <ExternalLink className="size-3.5" /> abrir arquivo
                                </a>
                            ) : null}
                        </div>
                        {file.problem ? <p className="mt-2 text-xs text-danger">Problema: {file.problem}</p> : null}
                        {file.transcript ? (
                            <div className="mt-3 border-t border-line pt-3">
                                <h4 className="mb-1 text-xs font-medium text-faint">Transcrição</h4>
                                <p className="whitespace-pre-wrap">{file.transcript}</p>
                            </div>
                        ) : null}
                        {file.pages.length === 0 && !file.transcript ? <p className="mt-2 text-xs text-muted">Nenhum dado foi lido deste arquivo.</p> : null}
                        {file.pages.map((page) => (
                            <PageReading key={page.page} page={page} many={file.pages.length > 1} />
                        ))}
                    </section>
                );
            })}
        </div>
    );
}

function PageReading({ page, many }: { page: FileReading['pages'][number]; many: boolean }) {
    const notes = [...page.problems, ...page.quality.filter((q) => !page.problems.some((p) => p.includes(q)))];
    return (
        <div className="mt-3 space-y-3 border-t border-line pt-3">
            <p className="text-xs text-muted">
                {many ? `Página ${page.page} · ` : ''}
                <b className="font-medium text-fg">{page.type ?? 'Tipo não identificado'}</b>
                {page.detail ? ` · ${page.detail}` : ''}
                {page.confidence !== null ? ` · ${percent(page.confidence)} de certeza do tipo` : ''}
                {page.reused ? ' · leitura reaproveitada de um envio igual' : ''}
            </p>
            {page.impediments.map((text) => (
                <p key={text} className="rounded-2xl bg-warning/10 px-3 py-2 text-xs text-warning">
                    Impede o benefício: {text}
                </p>
            ))}

            {page.fields.length > 0 ? (
                <div>
                    <h4 className="mb-1 text-xs font-medium text-faint">Dados extraídos</h4>
                    <dl className="divide-y divide-line">
                        {page.fields.map((f) => (
                            <div key={f.key} className="grid gap-x-4 py-1.5 sm:grid-cols-[180px_1fr_auto]">
                                <dt className="text-xs leading-5 text-muted">{f.label}</dt>
                                <dd className="min-w-0 break-words whitespace-pre-wrap">{f.value}</dd>
                                <dd className={cn('text-[11px] leading-5 text-faint', f.confidence !== null && f.confidence < 0.8 && 'text-warning')}>
                                    {f.confidence !== null ? percent(f.confidence) : ''}
                                    {f.used === false ? ' · não usado' : ''}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    {page.fields.some((f) => f.masked) ? <p className="mt-1 text-[11px] text-faint">Dados pessoais mascarados: seu usuário não tem permissão para vê-los.</p> : null}
                </div>
            ) : (
                <p className="text-xs text-muted">Nenhum dado extraído.</p>
            )}
            {page.missing.length > 0 ? (
                <p className="text-xs text-muted">
                    <span className="text-faint">Não encontrados:</span> {page.missing.join(', ')}
                </p>
            ) : null}

            {page.checks.length > 0 ? (
                <div>
                    <h4 className="mb-1 text-xs font-medium text-faint">Conferências</h4>
                    <ul className="space-y-1 text-xs">
                        {page.checks.map((c) => (
                            <li key={c.text} className={cn('flex items-start gap-1.5', c.ok ? 'text-muted' : 'text-danger')}>
                                {c.ok ? <CircleCheck className="mt-px size-3.5 shrink-0 text-success" /> : <CircleX className="mt-px size-3.5 shrink-0" />}
                                {c.text}
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
            {notes.length > 0 ? (
                <p className="text-xs text-muted">
                    <span className="text-faint">Qualidade da imagem:</span> {notes.join(', ')}
                </p>
            ) : null}
        </div>
    );
}
