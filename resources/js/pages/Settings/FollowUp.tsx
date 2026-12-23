import { Link, router, useForm, usePage } from '@inertiajs/react';
import { PageHeader } from '@/components/data';
import { Switch } from '@/components/Switch';
import { Badge, Button, Field, Input, Select } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';

interface Settings {
    enabled: boolean;
    agent_id: string | null;
    days: number[];
    start_hour: number;
    end_hour: number;
    skip_stages: string[];
    offer: string;
    templates: string[];
    template_language: string;
    template_variable: boolean;
    lookback_days: number;
}

interface Lead {
    id: string;
    conversationId: string;
    contact: string;
    status: string;
    sent: number;
    step: number;
    note: string | null;
    lastContactAt: string | null;
}

interface TeamRow {
    id: string;
    name: string;
    hasWebhook: boolean;
    hasToken: boolean;
    settings: Settings;
    leads: Lead[];
}

interface Props {
    agents: { id: string; name: string }[];
    teams: TeamRow[];
}

const list = (text: string) =>
    text
        .split(',')
        .map((v) => v.trim())
        .filter((v) => v !== '');

export default function FollowUp({ agents, teams }: Props) {
    const { tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}/configuracoes`;

    return (
        <AppLayout
            title="Follow-up de leads"
            header={
                <PageHeader title="Follow-up de leads" subtitle="Um agente retoma quem não fechou e assume a conversa para fechar a venda.">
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
                        <li>A cada 10 minutos o sistema procura quem parou de responder e não está em uma etapa encerrada.</li>
                        <li>São até 5 contatos por cliente, somando todas as retomadas. Depois do primeiro, o agente de follow-up passa a atender a conversa.</li>
                        <li>
                            O WhatsApp só aceita texto livre até <strong>24 horas</strong> depois da última mensagem do cliente. Depois disso o contato só sai com um{' '}
                            <strong>modelo aprovado na Meta</strong>.
                        </li>
                        <li>Só texto: áudio e ligação continuam com a equipe.</li>
                    </ul>
                    <Button type="button" variant="ghost" className="mt-3" onClick={() => router.post(`${base}/follow-up/agente`)}>
                        Criar o agente “Vendedor de follow-up”
                    </Button>
                </section>
                {teams.length === 0 ? <p className="text-sm text-faint">Nenhuma equipe ainda. Uma equipe é um supervisor publicado com os atendentes dele.</p> : null}
                {teams.map((t) => (
                    <TeamCard key={t.id} team={t} agents={agents} url={`${base}/follow-up/${t.id}`} />
                ))}
            </div>
        </AppLayout>
    );
}

function TeamCard({ team, agents, url }: { team: TeamRow; agents: Props['agents']; url: string }) {
    const { tenant } = usePage().props;
    const s = team.settings;
    const form = useForm({
        enabled: s.enabled,
        agent_id: s.agent_id ?? '',
        days: s.days.join(', '),
        start_hour: s.start_hour,
        end_hour: s.end_hour,
        skip_stages: s.skip_stages.join(', '),
        offer: s.offer,
        templates: [0, 1, 2, 3, 4].map((i) => s.templates[i] ?? ''),
        template_language: s.template_language,
        template_variable: s.template_variable,
        lookback_days: s.lookback_days,
    });
    const errors = form.errors as Record<string, string>;
    const days = list(form.data.days).map(Number);

    return (
        <section className="rounded-3xl border border-line bg-surface p-5">
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ ...d, agent_id: d.agent_id || null, days: list(d.days).map(Number), skip_stages: list(d.skip_stages) }));
                    form.put(url, { preserveScroll: true });
                }}
            >
                <header className="flex items-center justify-between gap-3">
                    <h2 className="text-sm font-semibold">{team.name}</h2>
                    <Switch checked={form.data.enabled} onChange={(v) => form.setData('enabled', v)} label={`Follow-up da ${team.name}`} disabled={!team.hasWebhook} />
                </header>
                {errors.enabled ? <p className="text-xs text-danger">{errors.enabled}</p> : null}
                {!team.hasToken ? <p className="rounded-2xl bg-warning/10 p-3 text-sm text-warning">Sem o token da Meta no webhook desta equipe, nada é enviado.</p> : null}
                <Field label="Agente que faz o follow-up" error={errors.agent_id}>
                    <Select value={form.data.agent_id} onChange={(e) => form.setData('agent_id', e.target.value)}>
                        <option value="">Escolha um agente publicado</option>
                        {agents.map((a) => (
                            <option key={a.id} value={a.id}>
                                {a.name}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field label="Dias dos contatos" hint="Contados da última mensagem do cliente." error={errors.days}>
                    <Input value={form.data.days} onChange={(e) => form.setData('days', e.target.value)} />
                </Field>
                <div className="grid grid-cols-3 gap-3">
                    <Field label="Das (hora)" error={errors.start_hour}>
                        <Input type="number" value={form.data.start_hour} onChange={(e) => form.setData('start_hour', Number(e.target.value))} />
                    </Field>
                    <Field label="Até (hora)" error={errors.end_hour}>
                        <Input type="number" value={form.data.end_hour} onChange={(e) => form.setData('end_hour', Number(e.target.value))} />
                    </Field>
                    <Field label="Leads de até (dias)" error={errors.lookback_days}>
                        <Input type="number" value={form.data.lookback_days} onChange={(e) => form.setData('lookback_days', Number(e.target.value))} />
                    </Field>
                </div>
                <Field label="Etapas que não recebem follow-up" hint="Chaves separadas por vírgula." error={errors.skip_stages}>
                    <Input value={form.data.skip_stages} onChange={(e) => form.setData('skip_stages', e.target.value)} />
                </Field>
                <Field label="Condição atual (opcional)" hint="Oferta e prazo verdadeiros. O agente só fala em prazo se estiver escrito aqui." error={errors.offer}>
                    <Input value={form.data.offer} onChange={(e) => form.setData('offer', e.target.value)} />
                </Field>
                <div className="space-y-2">
                    <p className="text-[13px] font-medium">Modelos aprovados na Meta, por contato</p>
                    {days.slice(0, 5).map((day, i) => (
                        <Field key={i} label={`Contato ${i + 1} (dia ${day})`} error={errors[`templates.${i}`]}>
                            <Input
                                value={form.data.templates[i]}
                                placeholder="nome_do_modelo (vazio = só dentro das 24 h)"
                                onChange={(e) =>
                                    form.setData(
                                        'templates',
                                        form.data.templates.map((v, j) => (j === i ? e.target.value : v)),
                                    )
                                }
                            />
                        </Field>
                    ))}
                    <Field label="Idioma dos modelos" error={errors.template_language}>
                        <Input value={form.data.template_language} onChange={(e) => form.setData('template_language', e.target.value)} />
                    </Field>
                    <label className="flex items-center justify-between gap-2 text-sm">
                        Os modelos têm a variável {'{{1}}'}, preenchida com a mensagem do agente
                        <Switch checked={form.data.template_variable} onChange={(v) => form.setData('template_variable', v)} label="Modelos com variável" />
                    </label>
                </div>
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing || !team.hasWebhook}>
                        Salvar
                    </Button>
                </div>
            </form>
            {team.leads.length > 0 ? (
                <ul className="mt-4 divide-y divide-line border-t border-line">
                    {team.leads.map((l) => (
                        <li key={l.id} className="flex items-center gap-3 py-2 text-sm">
                            <Link href={`/painel/${tenant?.slug}/conversas/${l.conversationId}`} className="text-accent hover:underline">
                                {l.contact || 'conversa'}
                            </Link>
                            <span className="min-w-0 flex-1 truncate text-xs text-muted">
                                {l.note ?? (l.lastContactAt ? `último contato em ${new Date(l.lastContactAt).toLocaleString('pt-BR')}` : 'aguardando o primeiro contato')}
                            </span>
                            <Badge>{l.status}</Badge>
                            <span className="text-xs text-muted">{l.sent} enviado(s)</span>
                        </li>
                    ))}
                </ul>
            ) : null}
        </section>
    );
}
