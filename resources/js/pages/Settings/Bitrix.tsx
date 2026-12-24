import { Link, router, useForm, usePage } from '@inertiajs/react';
import { PageHeader } from '@/components/data';
import { Switch } from '@/components/Switch';
import { Button, Field, Input } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';

interface Props {
    settings: {
        enabled: boolean;
        category_id: number;
        stage_id: string;
        source_id: string;
        title_prefix: string;
        responsible_id: number | null;
        notify_user_ids: number[];
    };
    webhook: { host: string; userId: number } | null;
    counts: Partial<Record<'pendente' | 'concluido' | 'falhou', number>>;
}

const ids = (text: string) =>
    text
        .split(/[\s,;]+/)
        .filter((v) => v !== '')
        .map(Number);

export default function Bitrix({ settings: s, webhook, counts }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/configuracoes`;
    const form = useForm({
        enabled: s.enabled,
        category_id: s.category_id,
        stage_id: s.stage_id,
        source_id: s.source_id,
        title_prefix: s.title_prefix,
        responsible_id: s.responsible_id === null ? '' : String(s.responsible_id),
        notify_user_ids: s.notify_user_ids.join(', '),
    });
    const errors = form.errors as Record<string, string>;
    const notifyError = Object.entries(errors).find(([k]) => k.startsWith('notify_user_ids'))?.[1];

    return (
        <AppLayout
            title="Bitrix24"
            header={
                <PageHeader title="Bitrix24" subtitle="Cria o contato e o deal quando o cliente conclui a adesão.">
                    <Link href={base} className="text-xs text-accent hover:underline">
                        Voltar às configurações
                    </Link>
                </PageHeader>
            }
        >
            <div className="mx-auto max-w-3xl space-y-5 p-6">
                <section className="rounded-3xl border border-line bg-surface-2 p-5 text-sm text-muted">
                    <p className="font-medium text-fg">Como funciona</p>
                    <ul className="mt-2 list-disc space-y-1 pl-5">
                        <li>O envio acontece quando o fluxo publicado passa pelo nó “Enviar ao Bitrix24”. Cada conversa gera um deal só.</li>
                        <li>Contato com o mesmo telefone ou e-mail e o mesmo nome é reaproveitado, sem alterar os dados dele.</li>
                        <li>Unidade, distribuidora, estado e grupo são conferidos com as opções atuais do Bitrix. O que não for reconhecido fica vazio e aparece no aviso.</li>
                        <li>Conversas do simulador e reexecuções de teste nunca são enviadas.</li>
                    </ul>
                </section>

                <form
                    className="space-y-4 rounded-3xl border border-line bg-surface p-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((d) => ({ ...d, responsible_id: d.responsible_id || null, notify_user_ids: ids(d.notify_user_ids) }));
                        form.put(`${base}/bitrix`, { preserveScroll: true });
                    }}
                >
                    <header className="flex items-center justify-between gap-3">
                        <h2 className="text-sm font-semibold">Enviar as adesões ao Bitrix24</h2>
                        <Switch checked={form.data.enabled} onChange={(v) => form.setData('enabled', v)} label="Enviar as adesões ao Bitrix24" />
                    </header>
                    {errors.enabled ? <p className="text-xs text-danger">{errors.enabled}</p> : null}
                    {webhook ? (
                        <p className="rounded-2xl bg-surface-2 p-3 text-sm text-muted">
                            Webhook lido do <code>.env</code>: <strong>{webhook.host}</strong>, usuário <strong>{webhook.userId}</strong>, que aparece como “Criado por”.
                        </p>
                    ) : (
                        <p className="rounded-2xl bg-warning/10 p-3 text-sm text-warning">
                            Sem webhook. Preencha <code>ANE_BITRIX_WEBHOOK_URL</code> no <code>.env</code> do servidor (permissões crm e im) e reinicie os processos.
                        </p>
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Pipeline" error={errors.category_id}>
                            <Input type="number" min={0} value={form.data.category_id} onChange={(e) => form.setData('category_id', Number(e.target.value))} />
                        </Field>
                        <Field label="Fase do negócio" error={errors.stage_id}>
                            <Input value={form.data.stage_id} placeholder="C42:UC_M3Y7VP" onChange={(e) => form.setData('stage_id', e.target.value)} />
                        </Field>
                        <Field label="Fonte (código)" error={errors.source_id} hint="Vale para o deal e o contato. WEBFORM = AllpFit.">
                            <Input value={form.data.source_id} onChange={(e) => form.setData('source_id', e.target.value)} />
                        </Field>
                        <Field label="Responsável (ID do usuário)" error={errors.responsible_id}>
                            <Input value={form.data.responsible_id} inputMode="numeric" onChange={(e) => form.setData('responsible_id', e.target.value)} />
                        </Field>
                        <Field label="Início do nome do deal" error={errors.title_prefix} hint="Em seguida vem o nome do cliente em maiúsculas.">
                            <Input value={form.data.title_prefix} onChange={(e) => form.setData('title_prefix', e.target.value)} />
                        </Field>
                        <Field label="Avisar os usuários (IDs)" error={notifyError} hint="Separados por vírgula.">
                            <Input value={form.data.notify_user_ids} onChange={(e) => form.setData('notify_user_ids', e.target.value)} />
                        </Field>
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="secondary" disabled={!webhook} onClick={() => router.post(`${base}/bitrix/testar`, {}, { preserveScroll: true })}>
                            Testar conexão
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            Salvar
                        </Button>
                    </div>
                </form>

                <section className="flex items-center gap-4 rounded-3xl border border-line bg-surface p-5">
                    <div className="min-w-0 flex-1">
                        <h2 className="text-sm font-semibold">Histórico de envios</h2>
                        <p className="mt-1 text-sm text-muted">
                            {counts.concluido ?? 0} enviados · {counts.pendente ?? 0} em andamento · {counts.falhou ?? 0} com falha
                        </p>
                    </div>
                    <Link href={`${base}/bitrix/historico`} className="shrink-0 text-xs text-accent hover:underline">
                        Ver histórico
                    </Link>
                </section>
            </div>
        </AppLayout>
    );
}
