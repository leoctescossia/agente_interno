import { Link, router, usePage } from '@inertiajs/react';
import { Check, Copy, RefreshCw, Webhook } from 'lucide-react';
import { useState } from 'react';
import { Switch } from '@/components/Switch';
import { Button, Field, IconButton, Input, Select } from '@/components/ui';

export interface TeamWebhook {
    id: string;
    name: string;
    enabled: boolean;
    url: string | null;
    workflowId: string | null;
    waitS: number;
    hasMetaToken: boolean;
    sendImages: boolean;
    outboundLogUrl: string | null;
    outboundSentBy: string;
    lastReceivedAt: string | null;
    workflows: { id: string; name: string }[];
}

/** Endereço que só abre neste computador ou na rede local: o sistema de chats não alcança. */
const isLocal = (url: string) => /^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|\[?::1)/.test(new URL(url).hostname);

export function TeamWebhooks({ webhooks, maxWait }: { webhooks: TeamWebhook[]; maxWait: number }) {
    const { tenant } = usePage().props;
    return (
        <section className="rounded-3xl border border-line bg-surface p-5">
            <header className="mb-1 flex items-center gap-2">
                <Webhook className="size-4 text-muted" />
                <h2 className="text-sm font-semibold">Webhooks das equipes</h2>
                <span className="ml-auto flex gap-4 text-xs">
                    <Link href={`/painel/${tenant?.slug}/configuracoes/distribuicao`} className="text-accent hover:underline">
                        Distribuição de clientes
                    </Link>
                    <Link href={`/painel/${tenant?.slug}/webhooks/historico`} className="text-accent hover:underline">
                        Ver histórico de recebimentos
                    </Link>
                </span>
            </header>
            <p className="mb-4 text-sm text-muted">
                Cole o endereço da equipe no campo de webhook do número, no sistema de chats. Ele envia as mensagens e os arquivos, e a resposta do agente volta
                na mesma chamada.
            </p>
            {webhooks.length === 0 ? (
                <p className="text-sm text-faint">Nenhuma equipe ainda. Uma equipe é um supervisor publicado com os atendentes dele.</p>
            ) : null}
            <div className="divide-y divide-line">
                {webhooks.map((w) => (
                    <TeamRow key={w.id} webhook={w} maxWait={maxWait} />
                ))}
            </div>
        </section>
    );
}

function TeamRow({ webhook: w, maxWait }: { webhook: TeamWebhook; maxWait: number }) {
    const { tenant } = usePage().props;
    const [saving, setSaving] = useState(false);
    const [metaToken, setMetaToken] = useState('');
    const [logUrl, setLogUrl] = useState(w.outboundLogUrl ?? '');
    const [sentBy, setSentBy] = useState(w.outboundSentBy);
    const [copied, setCopied] = useState(false);
    const base = `/painel/${tenant?.slug}/configuracoes/webhooks/${w.id}`;
    const options = {
        preserveScroll: true,
        onStart: () => setSaving(true),
        onFinish: () => setSaving(false),
    };
    const save = (data: Record<string, string | number | boolean | null>) => router.put(base, data, options);
    const waits = [...new Set([25, 55, 90, maxWait, w.waitS])].filter((s) => s <= maxWait).sort((a, b) => a - b);

    const copy = async () => {
        await navigator.clipboard.writeText(w.url ?? '');
        setCopied(true);
        setTimeout(() => setCopied(false), 1500);
    };
    const rotate = () => {
        if (window.confirm('Trocar o endereço? O atual para de funcionar na hora, e você precisa colar o novo no sistema de chats.')) {
            router.post(`${base}/novo-endereco`, {}, options);
        }
    };

    return (
        <div className="py-4 first:pt-0 last:pb-0">
            <div className="flex items-start gap-4">
                <div className="min-w-0 flex-1">
                    <p className="text-sm font-medium">{w.name}</p>
                    <p className="mt-0.5 text-xs text-faint">
                        {w.lastReceivedAt
                            ? `Última mensagem recebida em ${new Date(w.lastReceivedAt).toLocaleString('pt-BR')}`
                            : 'Nenhuma mensagem recebida ainda'}
                    </p>
                </div>
                <Switch checked={w.enabled} onChange={(v) => save({ enabled: v })} label={`Webhook da ${w.name}`} disabled={saving} />
            </div>
            {w.url ? (
                <div className="mt-3 space-y-3">
                    <Field label="Endereço" hint="É secreto: quem tem o endereço consegue conversar com o agente.">
                        <div className="flex items-center gap-1">
                            <Input readOnly value={w.url} onFocus={(e) => e.target.select()} className="font-mono text-xs" />
                            <IconButton type="button" label="Copiar endereço" onClick={copy}>
                                {copied ? <Check className="size-4 text-success" /> : <Copy className="size-4" />}
                            </IconButton>
                            <IconButton type="button" label="Trocar endereço" onClick={rotate} disabled={saving}>
                                <RefreshCw className="size-4" />
                            </IconButton>
                        </div>
                    </Field>
                    {isLocal(w.url) ? (
                        <p className="text-xs text-warning">
                            Este endereço só funciona neste computador. Para o sistema de chats alcançar, abra o painel pelo endereço público do servidor e
                            copie de lá.
                        </p>
                    ) : null}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Fluxo que atende">
                            <Select value={w.workflowId ?? ''} disabled={saving} onChange={(e) => save({ workflow_id: e.target.value })}>
                                {w.workflows.some((f) => f.id === w.workflowId) ? null : (
                                    <option value="" disabled>
                                        Escolha um fluxo
                                    </option>
                                )}
                                {w.workflows.map((f) => (
                                    <option key={f.id} value={f.id}>
                                        {f.name}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Field
                            label="Espera máxima pela resposta"
                            hint="Use menos que o tempo limite do sistema de chats. O que passar do tempo sai na próxima mensagem do cliente."
                        >
                            <Select value={w.waitS} disabled={saving} onChange={(e) => save({ wait_s: Number(e.target.value) })}>
                                {waits.map((s) => (
                                    <option key={s} value={s}>
                                        {s} segundos
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    </div>
                    <Field
                        label="Token da Meta (opcional)"
                        hint="Baixa o arquivo direto da Meta quando o link principal falha e, se “Enviar imagens” estiver ligado, envia as imagens do agente. É o mesmo token da credencial “META API OFICIAL” do n8n, sem a palavra Bearer."
                    >
                        <div className="flex items-center gap-2">
                            <Input
                                type="password"
                                autoComplete="new-password"
                                value={metaToken}
                                placeholder={w.hasMetaToken ? 'Token guardado. Cole outro para trocar' : 'Cole o token'}
                                onChange={(e) => setMetaToken(e.target.value)}
                            />
                            <Button
                                type="button"
                                size="sm"
                                disabled={saving || metaToken.trim() === ''}
                                onClick={() =>
                                    router.put(
                                        base,
                                        { meta_token: metaToken.trim() },
                                        {
                                            ...options,
                                            onSuccess: () => setMetaToken(''),
                                        },
                                    )
                                }
                            >
                                Salvar
                            </Button>
                            {w.hasMetaToken ? (
                                <Button type="button" size="sm" variant="ghost" disabled={saving} onClick={() => save({ meta_token: null })}>
                                    Remover
                                </Button>
                            ) : null}
                        </div>
                    </Field>
                    <div className="space-y-3 rounded-2xl border border-line p-4">
                        <div className="flex items-start justify-between gap-4">
                            <div>
                                <div className="text-sm font-medium">Enviar imagem e instruções pelo WhatsApp</div>
                                <p className="mt-0.5 text-xs text-muted">
                                    O chat só lê o texto da resposta, então a imagem do agente (ex.: exemplo de fatura) chegava como link. Ligado, o texto que
                                    vem antes da imagem segue na resposta, e o Ane envia pela API oficial da Meta (com o token acima) a imagem e as mensagens
                                    que vêm depois dela, na ordem, avisando o agregador de cada uma para aparecerem na conversa.
                                </p>
                            </div>
                            <Switch
                                checked={w.sendImages}
                                onChange={(v) => save({ send_images: v })}
                                label={`Enviar imagens da ${w.name}`}
                                disabled={saving || (!w.hasMetaToken && !w.sendImages)}
                            />
                        </div>
                        {!w.hasMetaToken ? <p className="text-xs text-faint">Guarde o token da Meta acima para poder ligar.</p> : null}
                        {w.sendImages ? (
                            <div className="grid gap-3 md:grid-cols-2">
                                <Field
                                    label="Endereço do aviso ao agregador"
                                    hint="O mesmo do passo “log-outbound” do n8n (sem autenticação). Vazio: não avisa."
                                >
                                    <Input
                                        value={logUrl}
                                        placeholder="https://…/api/n8n/log-outbound"
                                        onChange={(e) => setLogUrl(e.target.value)}
                                        onBlur={() =>
                                            logUrl.trim() !== (w.outboundLogUrl ?? '') &&
                                            save({
                                                outbound_log_url: logUrl.trim() || null,
                                            })
                                        }
                                    />
                                </Field>
                                <Field label="Enviado por" hint="Vai no campo sent_by do aviso (no n8n era “cobranca”).">
                                    <Input
                                        value={sentBy}
                                        maxLength={60}
                                        onChange={(e) => setSentBy(e.target.value)}
                                        onBlur={() =>
                                            sentBy.trim() !== '' &&
                                            sentBy.trim() !== w.outboundSentBy &&
                                            save({
                                                outbound_sent_by: sentBy.trim(),
                                            })
                                        }
                                    />
                                </Field>
                            </div>
                        ) : null}
                    </div>
                </div>
            ) : null}
        </div>
    );
}
