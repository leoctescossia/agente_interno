import { Link, useForm, usePage } from '@inertiajs/react';
import { Bot, Plus, Workflow } from 'lucide-react';
import { useState } from 'react';
import { Dialog } from '@/components/Dialog';
import { Badge, Button, Field, Input, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { dateTime } from '@/lib/format';

interface WorkflowItem {
    id: string;
    name: string;
    description: string;
    active: boolean;
    version: number | null;
    draftChanged: boolean;
    nodes: number;
    agents: number;
    runs24h: number;
    lastRunAt: string | null;
    updatedAt: string;
}

export default function WorkflowsIndex({ workflows, canEdit }: { workflows: WorkflowItem[]; canEdit: boolean }) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/fluxos`;
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '', description: '' });

    return (
        <AppLayout
            title="Fluxos"
            header={
                <>
                    <div className="flex-1">
                        <h1 className="text-base font-semibold">Fluxos</h1>
                        <p className="text-xs text-muted">Como os agentes se organizam para responder. Só um fluxo atende as conversas por vez.</p>
                    </div>
                    {canEdit ? (
                        <Button size="sm" onClick={() => setOpen(true)}>
                            <Plus className="size-4" /> Novo fluxo
                        </Button>
                    ) : null}
                </>
            }
        >
            <div className="grid gap-4 p-6 md:grid-cols-2 2xl:grid-cols-3">
                {workflows.map((w) => (
                    <Link key={w.id} href={`${base}/${w.id}`} className="group rounded-3xl border border-line bg-surface p-5 shadow-soft transition hover:border-accent/50">
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 items-center justify-center rounded-2xl bg-surface-2">
                                <Workflow className="size-5 text-muted" />
                            </span>
                            <div className="min-w-0 flex-1">
                                <div className="truncate font-semibold">{w.name}</div>
                                <div className="line-clamp-2 text-xs text-muted">{w.description || 'Sem descrição'}</div>
                            </div>
                            {w.active ? <Badge tone="success">Ativo</Badge> : null}
                        </div>
                        <div className="mt-4 flex flex-wrap gap-2 text-xs text-muted">
                            <Badge>{w.version ? `v${w.version}` : 'Nunca publicado'}</Badge>
                            {w.draftChanged && w.version ? <Badge tone="warning">Rascunho alterado</Badge> : null}
                            <span className="inline-flex items-center gap-1">
                                <Bot className="size-3.5" /> {w.agents} agente(s) · {w.nodes} nós
                            </span>
                        </div>
                        <div className="mt-3 flex justify-between text-[11px] text-faint">
                            <span>
                                {w.runs24h} execuções em 24 h{w.lastRunAt ? ` · última ${dateTime(w.lastRunAt)}` : ' · nunca rodou'}
                            </span>
                            <span>editado {dateTime(w.updatedAt)}</span>
                        </div>
                    </Link>
                ))}
                {workflows.length === 0 ? (
                    <div className="col-span-full rounded-3xl border border-dashed border-line p-10 text-center text-sm text-muted">
                        Nenhum fluxo ainda. Crie um, arraste os agentes para o quadro e ligue-os até a Resposta final.
                    </div>
                ) : null}
            </div>

            <Dialog open={open} onOpenChange={setOpen} title="Novo fluxo">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(base);
                    }}
                    className="space-y-4"
                >
                    <Field label="Nome" error={form.errors.name}>
                        <Input autoFocus value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    </Field>
                    <Field label="Descrição" error={form.errors.description}>
                        <Textarea rows={2} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} />
                    </Field>
                    <div className="flex justify-end">
                        <Button type="submit" disabled={form.processing}>
                            Criar
                        </Button>
                    </div>
                </form>
            </Dialog>
        </AppLayout>
    );
}
