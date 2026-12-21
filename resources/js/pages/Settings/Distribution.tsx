import { Link, router, usePage } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { useState } from 'react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { PageHeader } from '@/components/data';
import { Switch } from '@/components/Switch';
import { Badge, Field, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import type { AgentShape } from '@/components/AgentAvatar';

interface AgentRow {
    id: string;
    name: string;
    shape: AgentShape;
    color: string;
    paused: boolean;
    busy: number;
    received: number;
}

interface TeamRow {
    id: string;
    name: string;
    hasWebhook: boolean;
    webhookOn: boolean;
    enabled: boolean;
    windowH: number;
    agents: AgentRow[];
}

const WINDOWS = [1, 2, 4, 8, 12, 24, 48, 72, 168];
const windowLabel = (h: number) => (h % 24 === 0 ? `${h / 24} dia${h / 24 > 1 ? 's' : ''}` : `${h} hora${h > 1 ? 's' : ''}`);

export default function Distribution({ teams }: { teams: TeamRow[] }) {
    const { tenant } = usePage().props;
    return (
        <AppLayout
            title="Distribuição de clientes"
            header={
                <PageHeader title="Distribuição de clientes" subtitle="Como os clientes novos de cada webhook são repartidos entre os atendentes da equipe.">
                    <Link href={`/painel/${tenant?.slug}/configuracoes`} className="text-xs text-accent hover:underline">
                        Voltar às configurações
                    </Link>
                </PageHeader>
            }
        >
            <div className="mx-auto max-w-3xl space-y-5 p-6">
                <section className="rounded-3xl border border-line bg-surface-2 p-5 text-sm text-muted">
                    <p className="font-medium text-fg">Como funciona</p>
                    <ul className="mt-2 list-disc space-y-1 pl-5">
                        <li>Cada cliente novo vai para o atendente da equipe com <strong>menos conversas ocupadas</strong> naquele momento. Se houver empate, vai para quem recebeu cliente há mais tempo.</li>
                        <li>O cliente fica <strong>sempre com o mesmo atendente</strong>: quando volta a escrever, continua com quem já o atendeu.</li>
                        <li>Não há limite por atendente nem fila de espera: se todos estiverem cheios, o cliente entra no menos ocupado.</li>
                        <li>Um atendente <strong>pausado</strong> não recebe clientes novos, mas continua atendendo os que já são dele.</li>
                        <li>O fluxo da equipe segue igual (mídia, base de conhecimento etc.): o atendente escolhido assume no lugar do atendente de entrada do fluxo.</li>
                    </ul>
                </section>
                {teams.length === 0 ? <p className="text-sm text-faint">Nenhuma equipe ainda. Uma equipe é um supervisor publicado com os atendentes dele.</p> : null}
                {teams.map((t) => (
                    <TeamCard key={t.id} team={t} />
                ))}
            </div>
        </AppLayout>
    );
}

function TeamCard({ team: t }: { team: TeamRow }) {
    const { tenant } = usePage().props;
    const [saving, setSaving] = useState(false);
    const url = `/painel/${tenant?.slug}/configuracoes/distribuicao/${t.id}`;
    const save = (data: Record<string, unknown>) => router.put(url, data as never, { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) });
    const paused = t.agents.filter((a) => a.paused).map((a) => a.id);
    const active = t.agents.length - paused.length;
    const togglePause = (id: string, pause: boolean) => save({ paused: pause ? [...paused, id] : paused.filter((p) => p !== id) });

    return (
        <section className="rounded-3xl border border-line bg-surface p-5">
            <header className="flex items-start gap-3">
                <Users className="mt-0.5 size-4 text-muted" />
                <div className="min-w-0 flex-1">
                    <h2 className="text-sm font-semibold">{t.name}</h2>
                    <p className="mt-0.5 text-xs text-faint">
                        {t.webhookOn ? 'Webhook ligado' : 'Webhook desligado (ligue em Configurações para receber clientes)'}
                        {t.enabled ? ` · ${active} de ${t.agents.length} atendentes recebendo clientes novos` : ''}
                    </p>
                </div>
                <Switch checked={t.enabled} onChange={(v) => save({ enabled: v })} label={`Distribuir os clientes da ${t.name}`} disabled={saving || t.agents.length === 0} />
            </header>

            {t.agents.length === 0 ? (
                <p className="mt-4 text-sm text-faint">Esta equipe ainda não tem atendentes publicados.</p>
            ) : (
                <>
                    {t.enabled && active === 0 ? (
                        <p className="mt-4 rounded-2xl bg-warning/10 p-3 text-sm text-warning">Todos os atendentes estão pausados: ninguém recebe cliente novo e o fluxo segue como se a distribuição estivesse desligada.</p>
                    ) : null}
                    <ul className="mt-4 divide-y divide-line">
                        {t.agents.map((a) => (
                            <li key={a.id} className="flex items-center gap-3 py-3">
                                <AgentAvatar shape={a.shape} color={a.color} size={36} />
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">{a.name}</p>
                                    <p className="text-xs text-muted">
                                        {a.busy} {a.busy === 1 ? 'conversa ocupada' : 'conversas ocupadas'} agora · {a.received} {a.received === 1 ? 'cliente recebido' : 'clientes recebidos'} no total
                                    </p>
                                </div>
                                {a.paused ? <Badge tone="warning">pausado</Badge> : null}
                                <span className="text-xs text-muted">{a.paused ? 'Pausado' : 'Recebendo'}</span>
                                <Switch checked={!a.paused} onChange={(on) => togglePause(a.id, !on)} label={`${a.name} recebe clientes novos`} disabled={saving} />
                            </li>
                        ))}
                    </ul>
                    <div className="mt-4 max-w-sm">
                        <Field label="Conversa ocupada" hint="Conta como ocupada a conversa em andamento (ou esperando o cliente) com mensagem dentro deste prazo. Passado o prazo, ela deixa de pesar na escolha.">
                            <Select value={t.windowH} disabled={saving} onChange={(e) => save({ window_h: Number(e.target.value) })}>
                                {[...new Set([...WINDOWS, t.windowH])]
                                    .sort((x, y) => x - y)
                                    .map((h) => (
                                        <option key={h} value={h}>
                                            Mensagem nas últimas {windowLabel(h)}
                                        </option>
                                    ))}
                            </Select>
                        </Field>
                    </div>
                </>
            )}
        </section>
    );
}
