import { usePage } from '@inertiajs/react';
import { Activity, Bot, Plug, Workflow } from 'lucide-react';
import { AppLayout } from '@/layouts/AppLayout';
import { AGENT_COLORS, AGENT_SHAPES, AgentAvatar } from '@/components/AgentAvatar';
import { Badge } from '@/components/ui';

const STEPS = [
    { icon: Plug, title: 'Conecte provedores', text: 'OpenAI, Anthropic, OpenRouter ou qualquer serviço compatível com OpenAI.' },
    { icon: Bot, title: 'Crie agentes', text: 'Instruções, modelo, ferramentas e avatar de cada agente.' },
    { icon: Workflow, title: 'Monte o fluxo', text: 'Ligue os agentes no canvas, defina as etapas do cliente e as passagens de vez.' },
    { icon: Activity, title: 'Acompanhe ao vivo', text: 'Veja os agentes conversando entre si, o raciocínio e o custo de cada passo.' },
];

export default function Dashboard() {
    const { auth, tenant } = usePage().props;
    const firstName = auth.user?.name.split(' ')[0] ?? '';

    return (
        <AppLayout title="Início">
            <div className="mx-auto max-w-4xl px-8 py-12">
                <div className="flex flex-wrap items-end gap-3" aria-hidden>
                    {AGENT_SHAPES.map((shape, i) => (
                        <AgentAvatar key={shape} shape={shape} color={AGENT_COLORS[i % AGENT_COLORS.length]} size={i % 3 === 1 ? 56 : 44} />
                    ))}
                </div>
                <h1 className="mt-8 text-3xl font-semibold tracking-tight">Olá, {firstName}</h1>
                <p className="mt-2 max-w-xl text-muted">
                    Esta é a plataforma de agentes de IA de <span className="text-fg">{tenant?.name}</span>. Os agentes trocam contexto e passam a vez entre si até chegar à resposta final para o cliente.
                </p>

                <div className="mt-10 grid gap-3 sm:grid-cols-2">
                    {STEPS.map(({ icon: Icon, title, text }, i) => (
                        <div key={title} className="rounded-3xl border border-line bg-surface-2/60 p-5">
                            <div className="flex items-center justify-between">
                                <span className="flex size-9 items-center justify-center rounded-2xl bg-surface text-fg shadow-soft">
                                    <Icon className="size-4" />
                                </span>
                                <Badge>Passo {i + 1}</Badge>
                            </div>
                            <h2 className="mt-4 font-semibold">{title}</h2>
                            <p className="mt-1 text-sm text-muted">{text}</p>
                        </div>
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}
