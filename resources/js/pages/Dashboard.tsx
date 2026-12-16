import { Link, usePage } from '@inertiajs/react';
import { Activity, Bot, Check, Plug, Workflow } from 'lucide-react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { Badge } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { usd } from '@/lib/format';

interface Props {
    stats: {
        activeConversations: number;
        executions24h: number;
        failed24h: number;
        deadDeliveries: number;
        cost1d: number;
        cost7d: number;
        cost30d: number;
    };
    setup: { providers: boolean; agents: boolean; workflow: boolean };
    agents: { id: string; name: string; key: string; shape: AgentShape; color: string; role: string }[];
}

export default function Dashboard({ stats, setup, agents }: Props) {
    const { auth, tenant } = usePage().props;
    const base = `/painel/${tenant?.slug}`;
    const firstName = auth.user?.name.split(' ')[0] ?? '';
    const steps = [
        { done: setup.providers, icon: Plug, title: 'Conecte um provedor', text: 'OpenAI, Anthropic, OpenRouter ou compatível com OpenAI.', href: 'provedores' },
        { done: setup.agents, icon: Bot, title: 'Crie e publique agentes', text: 'Instruções, modelo, ferramentas e avatar de cada agente.', href: 'agentes' },
        { done: setup.workflow, icon: Workflow, title: 'Publique e ative um fluxo', text: 'Ligue os agentes no quadro, com etapas e passagens de vez.', href: 'fluxos' },
    ];
    const ready = steps.every((s) => s.done);

    const tiles = [
        { label: 'Conversas ativas (24 h)', value: String(stats.activeConversations), href: 'conversas' },
        { label: 'Execuções (24 h)', value: String(stats.executions24h), note: stats.failed24h > 0 ? `${stats.failed24h} com falha` : undefined, href: 'execucoes' },
        { label: 'Entregas mortas', value: String(stats.deadDeliveries), note: stats.deadDeliveries > 0 ? 'reenvie em Entregas' : undefined, href: 'entregas' },
        { label: 'Custo 24 h', value: usd(stats.cost1d), href: 'custos' },
        { label: 'Custo 7 dias', value: usd(stats.cost7d), href: 'custos' },
        { label: 'Custo 30 dias', value: usd(stats.cost30d), href: 'custos' },
    ];

    return (
        <AppLayout title="Início">
            <div className="mx-auto max-w-5xl px-8 py-10">
                <h1 className="text-3xl font-semibold tracking-tight">Olá, {firstName}</h1>
                <p className="mt-2 max-w-xl text-muted">
                    Plataforma de agentes de IA de <span className="text-fg">{tenant?.name}</span>. Os agentes trocam contexto e passam a vez entre si até a resposta final para o cliente.
                </p>

                <div className="mt-8 grid gap-3 sm:grid-cols-3">
                    {tiles.map((t) => (
                        <Link key={t.label} href={`${base}/${t.href}`} className="rounded-3xl border border-line p-5 transition hover:bg-surface-2/60">
                            <div className="text-xs text-muted">{t.label}</div>
                            <div className="mt-1 text-2xl font-semibold">{t.value}</div>
                            {t.note ? <div className="mt-1 text-xs text-danger">{t.note}</div> : null}
                        </Link>
                    ))}
                </div>

                {!ready ? (
                    <div className="mt-8 grid gap-3 sm:grid-cols-3">
                        {steps.map(({ done, icon: Icon, title, text, href }, i) => (
                            <Link key={title} href={`${base}/${href}`} className={cn('rounded-3xl border border-line p-5 transition hover:bg-surface-2/60', done && 'opacity-60')}>
                                <div className="flex items-center justify-between">
                                    <span className="flex size-9 items-center justify-center rounded-2xl bg-surface-2">
                                        <Icon className="size-4" />
                                    </span>
                                    {done ? (
                                        <Badge tone="success">
                                            <Check className="size-3" /> feito
                                        </Badge>
                                    ) : (
                                        <Badge>Passo {i + 1}</Badge>
                                    )}
                                </div>
                                <h2 className="mt-4 font-semibold">{title}</h2>
                                <p className="mt-1 text-sm text-muted">{text}</p>
                            </Link>
                        ))}
                    </div>
                ) : null}

                <div className="mt-10 flex items-center justify-between">
                    <h2 className="font-semibold">Agentes</h2>
                    <Link href={`${base}/execucoes`} className="inline-flex items-center gap-1 text-sm text-accent hover:underline">
                        <Activity className="size-4" /> Execuções ao vivo
                    </Link>
                </div>
                <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {agents.map((a) => (
                        <Link key={a.id} href={`${base}/agentes/${a.id}`} className="flex items-center gap-3 rounded-3xl border border-line p-4 transition hover:bg-surface-2/60">
                            <AgentAvatar shape={a.shape} color={a.color} size={44} />
                            <div className="min-w-0">
                                <div className="truncate font-medium">{a.name}</div>
                                <div className="truncate text-xs text-muted">{a.role || `@${a.key}`}</div>
                            </div>
                        </Link>
                    ))}
                    {agents.length === 0 ? <p className="text-sm text-muted">Nenhum agente ainda.</p> : null}
                </div>
            </div>
        </AppLayout>
    );
}
