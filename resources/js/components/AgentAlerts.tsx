import { Link, usePage } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { usePoll } from '@/lib/poll';
import { dayAndTime } from '@/lib/team';
import type { AgentAlert } from '@/types';

function nextStep(a: AgentAlert): { text: string; action: string } {
    if (a.analysis === 'analisando') return { text: 'O supervisor está analisando a causa.', action: 'Ver os delírios' };
    if (a.pending > 0)
        return { text: a.pending === 1 ? '1 correção espera a sua aprovação.' : `${a.pending} correções esperam a sua aprovação.`, action: 'Ver e aprovar a correção' };
    if (a.analysis === 'pronta') return { text: 'A análise terminou sem correção pendente.', action: 'Ver a análise' };
    if (a.analysis === 'falhou') return { text: 'A análise da causa falhou.', action: 'Ver e analisar de novo' };
    return { text: 'A causa ainda não foi analisada.', action: 'Ver e analisar a causa' };
}

/** Avisos sobre agentes (D-151, D-152), em todas as telas do painel, sem precisar recarregar. */
export function AgentAlerts() {
    const { props, url } = usePage();
    const { tenant, agentAlerts } = props;
    const base = `/painel/${tenant?.slug}/alertas`;
    const [alerts, setAlerts] = useState<AgentAlert[]>(agentAlerts ?? []);
    useEffect(() => setAlerts(agentAlerts ?? []), [agentAlerts]);
    usePoll<AgentAlert[]>(tenant ? base : null, 20_000, setAlerts);

    return (
        <div role="alert" className="space-y-2 px-6 pt-4 empty:hidden">
            {alerts
                .filter((a) => !url.startsWith(`${base}/${a.id}`)) // a própria tela do aviso já diz tudo
                .map((a) => {
                    const step = nextStep(a);
                    return (
                        <div key={a.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-2xl border border-danger/40 bg-danger/10 px-4 py-3 text-sm">
                            <AlertTriangle className="size-4 shrink-0 text-danger" />
                            <p className="min-w-60 flex-1">
                                {a.text} <span className="whitespace-nowrap text-muted">{dayAndTime(a.at)}</span>
                                <span className="block font-medium">{step.text}</span>
                            </p>
                            <Link href={`${base}/${a.id}`} className="rounded-full bg-danger px-4 py-1.5 font-medium text-white hover:opacity-90">
                                {step.action}
                            </Link>
                        </div>
                    );
                })}
        </div>
    );
}
