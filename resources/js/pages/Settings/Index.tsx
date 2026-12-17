import { router, usePage } from '@inertiajs/react';
import { BadgeCheck, Laptop } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/data';
import { Switch } from '@/components/Switch';
import { Badge } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';

interface Props {
    localMode: boolean;
    testSupervision: boolean;
}

export default function SettingsIndex({ localMode, testSupervision }: Props) {
    const { tenant } = usePage().props;
    const [saving, setSaving] = useState(false);

    const toggle = (value: boolean) => {
        setSaving(true);
        router.put(`/painel/${tenant?.slug}/configuracoes`, { test_supervision: value }, { preserveScroll: true, onFinish: () => setSaving(false) });
    };

    return (
        <AppLayout title="Configurações" header={<PageHeader title="Configurações" subtitle="Opções desta empresa no painel." />}>
            <div className="scroll-thin h-full overflow-y-auto px-6 py-6">
                <div className="mx-auto max-w-2xl space-y-4">
                    <section className="rounded-3xl border border-line bg-surface p-5">
                        <header className="mb-4 flex items-center gap-2">
                            <Laptop className="size-4 text-muted" />
                            <h2 className="text-sm font-semibold">Modo local</h2>
                            {localMode ? <Badge tone="success">ativo neste servidor</Badge> : <Badge>indisponível</Badge>}
                        </header>
                        {!localMode ? (
                            <p className="mb-4 text-sm text-muted">Estas opções só valem quando o sistema roda em desenvolvimento (APP_ENV=local). Em produção ficam desligadas.</p>
                        ) : null}
                        <div className="flex items-start gap-4">
                            <div className="min-w-0 flex-1">
                                <p className="flex items-center gap-1.5 text-sm font-medium">
                                    <BadgeCheck className="size-4 text-accent" /> Supervisão nas conversas de teste
                                </p>
                                <p className="mt-1 text-sm text-muted">
                                    Cada resposta da aba Conversa de um agente passa pelo processo completo de supervisão, como num atendimento real: os supervisores revisam (sem
                                    amostragem), dão nota, deixam retornos que entram no contexto do agente, mandam a correção na própria conversa (se tiverem permissão) e acionam
                                    o gerente quando os erros se repetem.
                                </p>
                                <p className="mt-2 text-xs text-faint">
                                    Os retornos valem para o agente também nos atendimentos reais. Cada revisão é uma chamada ao modelo do supervisor (custo).
                                </p>
                            </div>
                            <Switch checked={localMode && testSupervision} onChange={toggle} label="Supervisão nas conversas de teste" disabled={!localMode || saving} />
                        </div>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
