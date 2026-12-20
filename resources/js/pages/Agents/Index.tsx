import { Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, ArrowUp, BadgeCheck, Brain, ChevronDown, FileText, History, Loader2, Paperclip, Plus, RotateCcw, Send, Sparkles, Square, Star, Trash2, Wrench, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AGENT_COLORS, AGENT_SHAPES, AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { Dialog } from '@/components/Dialog';
import { Switch } from '@/components/Switch';
import { FlowTestChat } from '@/components/FlowTestChat';
import { FeedbackEditForm, type Review, SupervisionReviewCard, VERDICT } from '@/components/SupervisionReview';
import { Badge, Button, Field, IconButton, Input, Segmented, Select, Textarea } from '@/components/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { dateTime, ms, usd } from '@/lib/format';
import { postForm, sendJson } from '@/lib/http';
import { attachmentProblem } from '@/lib/upload';

type AgentKind = 'atendimento' | 'supervisao';

type Level = 'supervisor' | 'gerente' | 'especialista_modelos';

const LEVEL_LABEL: Record<Level, string> = { supervisor: 'supervisor', gerente: 'gerente', especialista_modelos: 'especialista em modelos' };

interface AgentItem {
    id: string;
    key: string;
    kind: AgentKind;
    level: Level | null;
    name: string;
    role: string;
    shape: AgentShape;
    color: string;
    favorite: boolean;
    published: boolean;
    modelLabel: string | null;
    updatedAt: string;
}

interface Version {
    id: string;
    version: number;
    createdAt: string;
    publishedBy: string;
    notes: string | null;
    modelLabel: string;
    current: boolean;
}

interface Feedback {
    id: string;
    kind: 'bronca' | 'sugestao' | 'elogio';
    text: string;
    active: boolean;
    editedBy: string | null;
    from: string;
    to: string;
    executionId: string | null;
    createdAt: string;
}

interface PromptEdit {
    id: string;
    status: 'aplicado' | 'recusado' | 'desfeito';
    reason: string | null;
    before: string;
    after: string;
    from: string;
    to: string;
    version: number | null;
    executionId: string | null;
    revertedBy: string | null;
    editedBy: string | null;
    createdAt: string;
}

interface SupervisionSettings {
    nivel: Level;
    supervisiona: string[];
    amostragem: number;
    corrigir_cliente: boolean;
    ajustar_atendente: boolean;
    ajustes_por_dia: number;
    sugerir_modelo: boolean;
    permissoes: string[];
    relatorio: 'diario' | 'semanal' | 'desligado';
    repeticao: number;
}

const PERMISSIONS: { key: string; label: string; description: string }[] = [
    { key: 'prompt', label: 'Ajustar prompts', description: 'Reescrever o prompt de um agente de atendimento quando o erro se repete.' },
    { key: 'modelo', label: 'Trocar modelos', description: 'Subir para um modelo mais forte ou descer para um mais barato.' },
    { key: 'conhecimento', label: 'Propor itens na base', description: 'Escrever o que faltou ou estava errado na base de conhecimento.' },
    { key: 'parametro', label: 'Ajustar parâmetros', description: 'Limites do turno, histórico, tamanho das respostas, busca na base.' },
    { key: 'fluxo', label: 'Sugerir mudanças no fluxo', description: 'Passagens de vez, condições, novos agentes (você faz no editor).' },
    { key: 'editar_fluxos', label: 'Criar e editar fluxos', description: 'Monta fluxos próprios à vontade; pôr um deles para atender clientes espera sua aprovação.' },
];

/** Pede ao gerente uma análise agora, com um pedido opcional (ex.: "crie um fluxo de pós-venda"). */
function ManagerReportButton({ url, name, expert = false }: { url: string; name: string; expert?: boolean }) {
    const [open, setOpen] = useState(false);
    const [request, setRequest] = useState('');
    return (
        <>
            <Button variant="secondary" size="sm" className="mt-2 w-full" onClick={() => setOpen(true)}>
                {expert ? 'Verificar modelos agora' : 'Gerar relatório agora'}
            </Button>
            <Dialog
                open={open}
                onOpenChange={setOpen}
                title={`Pedir a ${name}`}
                description={
                    expert
                        ? 'Confere o modelo de todos os agentes, com o uso dos últimos 7 dias. Se quiser, peça algo específico.'
                        : 'Ele analisa os últimos 7 dias. Se quiser, peça algo específico.'
                }
            >
                <Textarea
                    rows={4}
                    value={request}
                    placeholder={
                        expert
                            ? 'Opcional. Ex.: vale a pena passar os atendentes para um modelo mais barato? Ou: o gpt-6.2-sol serve para os supervisores?'
                            : 'Opcional. Ex.: monte um fluxo de pós-venda com a Clara e o Especialista; ou: por que as broncas da Clara aumentaram?'
                    }
                    onChange={(e) => setRequest(e.target.value)}
                />
                <div className="mt-4 flex justify-end">
                    <Button onClick={() => router.post(`${url}/relatorio`, { pedido: request }, { preserveScroll: true, onSuccess: () => (setOpen(false), setRequest('')) })}>
                        {expert ? 'Pedir verificação' : 'Pedir análise'}
                    </Button>
                </div>
            </Dialog>
        </>
    );
}

interface AgentDetail {
    id: string;
    key: string;
    kind: AgentKind;
    supervision: SupervisionSettings | null;
    feedbacks: Feedback[];
    promptEdits: PromptEdit[];
    name: string;
    role: string;
    shape: AgentShape;
    color: string;
    favorite: boolean;
    instructions: string;
    promptMode: 'gerado' | 'manual';
    prompt: string;
    providerModelId: string | null;
    fallbackModelId: string | null;
    effort: string | null;
    showReasoning: boolean;
    maxOutputTokens: number;
    tools: string[];
    promptOutdated: boolean;
    unpublished: boolean;
    publishedVersion: number | null;
    versions: Version[];
}

interface ModelOption {
    id: string;
    label: string;
    model: string;
    connection: string;
    capabilities: Record<string, boolean>;
    maxOutputTokens: number | null;
    priced: boolean;
}

interface Props {
    agents: AgentItem[];
    selected: AgentDetail | null;
    compare: { version: number; lines: { op: ' ' | '-' | '+'; line: string }[] } | null;
    models: ModelOption[];
    tools: { key: string; label: string; description: string }[];
    efforts: string[];
    generatorModelId: string | null;
    canEdit: boolean;
}

const EFFORT_LABEL: Record<string, string> = { low: 'Baixo', medium: 'Médio', high: 'Alto', xhigh: 'Muito alto', max: 'Máximo' };

type Tab = 'conversa' | 'prompt' | 'config' | 'retornos' | 'versoes';

/** Ferramentas que fazem sentido para um agente de supervisão. */
const SUPERVISION_TOOLS = ['base_conhecimento'];

export const FEEDBACK_LABEL: Record<Feedback['kind'], string> = { bronca: 'Bronca', sugestao: 'Sugestão', elogio: 'Elogio' };
export const FEEDBACK_TONE: Record<Feedback['kind'], 'danger' | 'accent' | 'success'> = { bronca: 'danger', sugestao: 'accent', elogio: 'success' };

export default function AgentsIndex(props: Props) {
    const { agents, selected, canEdit } = props;
    const { tenant } = usePage().props;
    const base = `/painel/${tenant!.slug}/agentes`;
    const [creating, setCreating] = useState(false);
    const [tab, setTab] = useState<Tab>(props.compare ? 'versoes' : 'conversa');

    useEffect(() => {
        if (!selected && agents.length > 0) router.replace({ url: `${base}/${agents[0].id}`, preserveState: false });
    }, [selected, agents, base]);

    const favorites = agents.filter((a) => a.favorite).slice(0, 6);
    const others = agents.filter((a) => !favorites.includes(a));
    const groups: { label: string; list: AgentItem[] }[] = [
        { label: 'Atendimento', list: others.filter((a) => a.kind !== 'supervisao') },
        { label: 'Supervisores', list: others.filter((a) => a.kind === 'supervisao' && a.level === 'supervisor') },
        { label: 'Gerentes', list: others.filter((a) => a.level === 'gerente') },
        { label: 'Especialistas em modelos', list: others.filter((a) => a.level === 'especialista_modelos') },
    ].filter((g) => g.list.length > 0);

    return (
        <AppLayout title={selected ? selected.name : 'Agentes'}>
            <div className="flex h-full min-h-0">
                {/* Lista de agentes, no estilo de mensageiro */}
                <aside className="flex w-80 shrink-0 flex-col border-r border-line">
                    <div className="flex items-center justify-between px-4 pt-4 pb-2">
                        <h1 className="text-base font-semibold">Agentes</h1>
                        {canEdit ? (
                            <IconButton label="Novo agente" onClick={() => setCreating(true)}>
                                <Plus className="size-4" />
                            </IconButton>
                        ) : null}
                    </div>
                    {favorites.length > 0 ? (
                        <div className="grid grid-cols-3 gap-1 px-3 pb-2">
                            {favorites.map((a) => (
                                <Link
                                    key={a.id}
                                    href={`${base}/${a.id}`}
                                    className={cn(
                                        'flex flex-col items-center gap-1.5 rounded-2xl px-1 py-3 transition',
                                        selected?.id === a.id ? 'bg-surface-3' : 'hover:bg-surface-2',
                                    )}
                                >
                                    <AgentAvatar shape={a.shape} color={a.color} size={52} />
                                    <span className="w-full truncate text-center text-xs font-medium">{a.name}</span>
                                </Link>
                            ))}
                        </div>
                    ) : null}
                    <ul className="scroll-thin flex-1 space-y-0.5 overflow-y-auto px-2 pb-3">
                        {groups.map((g) => [
                            groups.length > 1 || g.label !== 'Atendimento' ? (
                                <li key={`h-${g.label}`} className="px-2.5 pt-3 pb-1 text-[11px] font-semibold tracking-wide text-faint uppercase">
                                    {g.label}
                                </li>
                            ) : null,
                            ...g.list.map((a) => (
                                <li key={a.id}>
                                    <Link
                                        href={`${base}/${a.id}`}
                                        className={cn(
                                            'flex items-center gap-3 rounded-2xl px-2.5 py-2.5 transition',
                                            selected?.id === a.id ? 'bg-surface-3' : 'hover:bg-surface-2',
                                        )}
                                    >
                                        <AgentAvatar shape={a.shape} color={a.color} size={40} />
                                        <span className="min-w-0 flex-1">
                                            <span className="flex items-center justify-between gap-2">
                                                <span className="truncate text-sm font-semibold">{a.name}</span>
                                                <span className="shrink-0 text-[11px] text-faint">{dateTime(a.updatedAt)}</span>
                                            </span>
                                            <span className="flex items-center gap-1.5">
                                                {!a.published ? <span className="size-1.5 shrink-0 rounded-full bg-warning" title="Ainda não publicado" /> : null}
                                                <span className="truncate text-[13px] text-muted">{a.role || a.modelLabel || 'Sem descrição'}</span>
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            )),
                        ])}
                        {agents.length === 0 ? (
                            <li className="px-4 py-10 text-center text-sm text-muted">
                                Nenhum agente ainda.
                                {canEdit ? (
                                    <Button size="sm" className="mt-4" onClick={() => setCreating(true)}>
                                        <Plus className="size-4" /> Criar o primeiro
                                    </Button>
                                ) : null}
                            </li>
                        ) : null}
                    </ul>
                </aside>

                {selected ? (
                    <AgentWorkspace key={selected.id} {...props} agent={selected} base={base} tab={tab} setTab={setTab} />
                ) : (
                    <div className="flex flex-1 items-center justify-center text-sm text-muted">Selecione ou crie um agente.</div>
                )}
            </div>
            <CreateAgentDialog open={creating} onClose={() => setCreating(false)} url={base} models={props.models} />
        </AppLayout>
    );
}

function AgentWorkspace(props: Props & { agent: AgentDetail; base: string; tab: Tab; setTab: (t: Tab) => void }) {
    const { agent, base, tab, setTab, canEdit } = props;
    const url = `${base}/${agent.id}`;
    const model = props.models.find((m) => m.id === agent.providerModelId);

    return (
        <>
            <section className="flex min-w-0 flex-1 flex-col">
                <header className="flex h-16 shrink-0 items-center justify-center gap-3 border-b border-line px-4">
                    <span className="inline-flex items-center gap-2 rounded-full bg-surface-2 py-1 pr-3.5 pl-1.5">
                        <AgentAvatar shape={agent.shape} color={agent.color} size={24} />
                        <span className="text-sm font-semibold">{agent.name}</span>
                    </span>
                    <Segmented<Tab>
                        value={tab}
                        onChange={setTab}
                        options={[
                            { value: 'conversa', label: 'Conversa de teste' },
                            { value: 'prompt', label: 'Instruções e prompt' },
                            { value: 'config', label: 'Configuração' },
                            { value: 'retornos', label: 'Retornos' },
                            { value: 'versoes', label: 'Versões' },
                        ]}
                    />
                </header>
                <div className="min-h-0 flex-1">
                    {tab === 'conversa' ? <TestModes agent={agent} url={url} /> : null}
                    {tab === 'prompt' ? <PromptTab {...props} url={url} /> : null}
                    {tab === 'config' ? <ConfigTab {...props} url={url} /> : null}
                    {tab === 'retornos' ? <FeedbackTab agent={agent} url={url} canEdit={canEdit} /> : null}
                    {tab === 'versoes' ? <VersionsTab {...props} url={url} /> : null}
                </div>
            </section>

            {/* Cartão do agente */}
            <aside className="scroll-thin hidden w-80 shrink-0 overflow-y-auto border-l border-line p-5 xl:block">
                <div className="flex flex-col items-center text-center">
                    <AgentAvatar shape={agent.shape} color={agent.color} size={96} />
                    <h2 className="mt-3 text-lg font-semibold">{agent.name}</h2>
                    <p className="mt-1 text-sm text-muted">{agent.role || 'Sem descrição'}</p>
                    <span className="mt-1 font-mono text-xs text-faint">@{agent.key}</span>
                    <div className="mt-3 flex flex-wrap justify-center gap-1.5">
                        {agent.kind === 'supervisao' ? <Badge tone="accent">{LEVEL_LABEL[agent.supervision?.nivel ?? 'supervisor']}</Badge> : null}
                        {agent.publishedVersion ? <Badge tone="success">publicado v{agent.publishedVersion}</Badge> : <Badge tone="warning">não publicado</Badge>}
                        {agent.unpublished && agent.publishedVersion ? <Badge tone="warning">alterações no rascunho</Badge> : null}
                    </div>
                </div>

                <dl className="mt-6 space-y-4 text-sm">
                    {agent.supervision?.nivel === 'especialista_modelos' ? (
                        <div>
                            <dt className="text-xs font-medium text-faint uppercase">Confere os modelos</dt>
                            <dd className="mt-1.5 text-sm">De todos os agentes ({props.agents.length})</dd>
                            <dd className="mt-1.5 text-xs text-muted">
                                {agent.supervision.relatorio === 'desligado' ? 'Verificação periódica desligada' : `Verificação ${agent.supervision.relatorio}`} ·{' '}
                                {agent.supervision.sugerir_modelo ? 'propõe trocas para você aprovar' : 'só relata, sem propor trocas'}
                            </dd>
                            {canEdit && agent.publishedVersion ? <ManagerReportButton url={url} name={agent.name} expert /> : null}
                        </div>
                    ) : agent.supervision ? (
                        <div>
                            <dt className="text-xs font-medium text-faint uppercase">{agent.supervision.nivel === 'gerente' ? 'Cuida dos supervisores' : 'Supervisiona'}</dt>
                            <dd className="mt-1.5 flex flex-wrap gap-1">
                                {agent.supervision.supervisiona.length === 0 ? <span className="text-warning">ninguém ainda</span> : null}
                                {props.agents
                                    .filter((a) => agent.supervision!.supervisiona.includes(a.id))
                                    .map((a) => (
                                        <Badge key={a.id}>{a.name}</Badge>
                                    ))}
                            </dd>
                            <dd className="mt-1.5 text-xs text-muted">
                                {agent.supervision.nivel === 'gerente'
                                    ? `Relatório ${agent.supervision.relatorio}${agent.supervision.repeticao > 0 ? ` · analisa quando um agente leva ${agent.supervision.repeticao} broncas em 7 dias` : ''}`
                                    : `${agent.supervision.amostragem}% dos turnos · ${agent.supervision.corrigir_cliente ? 'pode corrigir o cliente' : 'não fala com o cliente'}`}
                            </dd>
                            {agent.supervision.nivel === 'gerente' && canEdit && agent.publishedVersion ? <ManagerReportButton url={url} name={agent.name} /> : null}
                        </div>
                    ) : null}
                    <div>
                        <dt className="text-xs font-medium text-faint uppercase">Modelo</dt>
                        <dd className="mt-1">{model ? `${model.label} · ${model.connection}` : <span className="text-warning">não escolhido</span>}</dd>
                    </div>
                    {agent.effort ? (
                        <div>
                            <dt className="text-xs font-medium text-faint uppercase">Esforço de raciocínio</dt>
                            <dd className="mt-1">{EFFORT_LABEL[agent.effort] ?? agent.effort}</dd>
                        </div>
                    ) : null}
                    <div>
                        <dt className="text-xs font-medium text-faint uppercase">Ferramentas</dt>
                        <dd className="mt-1.5 flex flex-wrap gap-1">
                            {agent.tools.length === 0 ? <span className="text-muted">nenhuma</span> : null}
                            {agent.tools.map((t) => (
                                <Badge key={t} tone="accent">
                                    <Wrench className="size-3" />
                                    {props.tools.find((x) => x.key === t)?.label ?? t}
                                </Badge>
                            ))}
                        </dd>
                    </div>
                </dl>

                {canEdit ? (
                    <div className="mt-6 space-y-2">
                        <PublishBox agent={agent} url={url} />
                        <div className="flex gap-2">
                            <Button variant="secondary" size="sm" className="flex-1" onClick={() => router.patch(url, { favorite: !agent.favorite }, { preserveScroll: true })}>
                                <Star className={cn('size-4', agent.favorite && 'fill-current text-warning')} /> {agent.favorite ? 'Favorito' : 'Favoritar'}
                            </Button>
                            <IconButton
                                label="Arquivar agente"
                                onClick={() => {
                                    if (confirm(`Arquivar ${agent.name}? Ele deixa de aparecer na lista.`)) router.delete(url);
                                }}
                            >
                                <Trash2 className="size-4 text-danger" />
                            </IconButton>
                        </div>
                    </div>
                ) : null}
            </aside>
        </>
    );
}

function PublishBox({ agent, url }: { agent: AgentDetail; url: string }) {
    const form = useForm({ notes: '' });
    const { errors } = usePage().props;
    const disabled = !agent.unpublished || form.processing;
    return (
        <form
            className="space-y-2 rounded-2xl bg-surface-2 p-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`${url}/publicar`, { preserveScroll: true, onSuccess: () => form.reset() });
            }}
        >
            <Input placeholder="O que mudou? (opcional)" value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} className="h-9 bg-surface" />
            <Button type="submit" size="sm" className="w-full" disabled={disabled}>
                {agent.unpublished ? 'Publicar rascunho' : 'Tudo publicado'}
            </Button>
            {['provider_model_id', 'prompt', 'fallback_model_id', 'supervision'].map((k) =>
                errors[k] ? (
                    <p key={k} className="text-[13px] text-danger">
                        {errors[k]}
                    </p>
                ) : null,
            )}
        </form>
    );
}

interface ChatEntry {
    id?: string;
    origin?: 'supervisao';
    from?: string;
    role: 'user' | 'assistant';
    text: string;
    reasoning?: string | null;
    latencyMs?: number;
    costMicros?: number | null;
    error?: boolean;
    /** Marcador local de resposta interrompida pelo botão parar (não é salvo). */
    stopped?: boolean;
    attachment?: { name: string; kind: 'imagem' | 'pdf'; pages: number; totalPages: number } | null;
}

interface TestChatRef {
    id: string;
    title: string;
    count: number;
    costMicros: number;
    updatedAt: string;
}

/** Conversa de teste com o rascunho do agente; fica gravada por pessoa (D-122). */
function TestAttachmentView({ attachment, src }: { attachment: NonNullable<ChatEntry['attachment']>; src: string | null }) {
    const pages = src ? Array.from({ length: attachment.pages }, (_, p) => p) : [];
    return (
        <div className="flex max-w-[75%] flex-col items-end gap-1">
            {pages.length > 0 ? (
                <div className="flex flex-wrap justify-end gap-1.5">
                    {pages.map((p) => (
                        <a key={p} href={`${src}/${p}`} target="_blank" rel="noreferrer">
                            <img src={`${src}/${p}`} alt={`${attachment.name} — página ${p + 1}`} className="h-32 w-auto rounded-2xl border border-line object-cover" />
                        </a>
                    ))}
                </div>
            ) : null}
            <span className="inline-flex items-center gap-1 px-2 text-[11px] text-faint">
                {attachment.kind === 'pdf' ? <FileText className="size-3" /> : <Paperclip className="size-3" />}
                {attachment.name}
                {attachment.kind === 'pdf' && attachment.totalPages > 0
                    ? ` · ${attachment.totalPages} pág.${attachment.totalPages > attachment.pages ? ` (só as ${attachment.pages} primeiras vão como imagem)` : ''}`
                    : ''}
            </span>
        </div>
    );
}

/**
 * Conversa de teste. Se o agente está no fluxo ativo, ela passa SEMPRE pelo fluxo (gatilho, leitura de
 * arquivos, demais agentes, supervisão), com o rascunho deste agente; senão, fala direto com o rascunho.
 */
function TestModes({ agent, url }: { agent: AgentDetail; url: string }) {
    const [flow, setFlow] = useState<{ name: string; version: number; includesAgent: boolean } | null | undefined>(undefined);
    useEffect(() => {
        setFlow(undefined);
        void sendJson<{ flow: { name: string; version: number; includesAgent: boolean } | null }>('GET', `${url}/testes-fluxo`).then(({ ok, data }) => setFlow(ok ? data.flow : null));
    }, [url]);
    if (flow === undefined) {
        return (
            <div className="flex h-full items-center justify-center text-sm text-muted">
                <Loader2 className="mr-2 size-4 animate-spin" /> Verificando o fluxo ativo…
            </div>
        );
    }
    if (flow && flow.includesAgent) return <FlowTestChat agent={agent} url={url} />;
    return (
        <div className="flex h-full flex-col">
            <p className="border-b border-line px-6 py-2 text-xs text-muted">
                {flow
                    ? `${agent.name} não está no fluxo ativo (${flow.name}): a conversa vai direto para o rascunho, sem fluxo, e não entra no histórico de execuções.`
                    : 'Nenhum fluxo ativo: a conversa vai direto para o rascunho, sem fluxo, e não entra no histórico de execuções.'}
            </p>
            <div className="min-h-0 flex-1">
                <TestChat agent={agent} url={url} />
            </div>
        </div>
    );
}

function TestChat({ agent, url }: { agent: AgentDetail; url: string }) {
    const [entries, setEntries] = useState<ChatEntry[]>([]);
    const [chatId, setChatId] = useState<string | null>(null);
    const [chats, setChats] = useState<TestChatRef[]>([]);
    const [draft, setDraft] = useState('');
    const [busy, setBusy] = useState(false);
    const [file, setFile] = useState<File | null>(null);
    const [reviews, setReviews] = useState<(Review & { messageId: string | null })[]>([]);
    // Respostas enviadas à supervisão cuja revisão ainda não chegou (consulta a cada 3 s, até 3 min).
    const [pending, setPending] = useState<{ messageId: string; until: number } | null>(null);
    const fileRef = useRef<HTMLInputElement>(null);
    const endRef = useRef<HTMLDivElement>(null);
    // Pedido em andamento: o botão parar cancela a espera e avisa o servidor para não guardar a resposta.
    const running = useRef<{ id: string; controller: AbortController } | null>(null);
    const stop = () => {
        const current = running.current;
        if (!current) return;
        running.current = null;
        current.controller.abort();
        void sendJson('POST', `${url}/testar/parar`, { request_id: current.id });
        setBusy(false);
        setEntries((cur) => [...cur, { role: 'assistant', text: 'Resposta interrompida.', stopped: true }]);
    };
    // Revisões da supervisão ficam num painel ao lado, fora da conversa (a escolha de mostrar fica salva).
    const [showPanel, setShowPanel] = useState(() => (typeof window === 'undefined' ? true : window.localStorage.getItem('ane.teste.painelSupervisao') !== '0'));
    const [focused, setFocused] = useState<string | null>(null);
    const togglePanel = (value: boolean) => {
        setShowPanel(value);
        window.localStorage.setItem('ane.teste.painelSupervisao', value ? '1' : '0');
    };
    const focusReview = (id: string) => {
        togglePanel(true);
        setFocused(id);
        window.setTimeout(() => document.getElementById(`revisao-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 50);
    };
    const hasSupervision = reviews.length > 0 || pending !== null;
    const repliesCost = entries.reduce((sum, e) => sum + (e.costMicros ?? 0), 0);
    const chatCost = repliesCost + reviews.reduce((sum, r) => sum + (r.costMicros ?? 0), 0);

    useEffect(() => {
        endRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [entries, busy]);

    const loadList = async () => {
        const { ok, data } = await sendJson<{ chats: TestChatRef[] }>('GET', `${url}/testes`);
        if (ok) setChats(data.chats);
        return ok ? data.chats : [];
    };
    const open = async (id: string | null) => {
        setChatId(id);
        if (id !== chatId) {
            setEntries([]);
            setReviews([]);
        }
        if (id === null) return null;
        const { ok, data } = await sendJson<{ messages: ChatEntry[]; reviews: (Review & { messageId: string | null })[] }>('GET', `${url}/testes/${id}`);
        if (ok) {
            setEntries(data.messages);
            setReviews(data.reviews);
        }
        return ok ? data : null;
    };
    useEffect(() => {
        if (!pending || !chatId) return;
        const timer = window.setInterval(async () => {
            const data = await open(chatId);
            if ((data && data.reviews.some((r) => r.messageId === pending.messageId)) || Date.now() > pending.until) setPending(null);
        }, 3000);
        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pending, chatId]);
    useEffect(() => {
        // Abre a conversa mais recente ao entrar na aba.
        void loadList().then((list) => (list[0] ? open(list[0].id) : undefined));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [agent.id]);

    const send = async () => {
        const text = draft.trim();
        if ((!text && !file) || busy) return;
        const problem = attachmentProblem(file);
        if (problem) {
            window.alert(problem);
            return;
        }
        const body = new FormData();
        if (chatId) body.append('chat_id', chatId);
        body.append('text', text);
        if (file) body.append('file', file);
        const requestId = crypto.randomUUID();
        body.append('request_id', requestId);
        const controller = new AbortController();
        running.current = { id: requestId, controller };
        setEntries((cur) => [...cur, { role: 'user', text, attachment: file ? { name: file.name, kind: file.type === 'application/pdf' ? 'pdf' : 'imagem', pages: 0, totalPages: 0 } : null }]);
        setDraft('');
        setFile(null);
        if (fileRef.current) fileRef.current.value = '';
        setBusy(true);
        let response;
        try {
            response = await postForm<{ chat?: TestChatRef; messages?: ChatEntry[]; supervision?: boolean; stopped?: boolean; message?: string; errors?: Record<string, string[]> }>(
                `${url}/testar`,
                body,
                controller.signal,
            );
        } catch {
            return; // parado pela pessoa (o servidor descarta a resposta)
        }
        if (running.current?.id !== requestId) return;
        running.current = null;
        const { data } = response;
        setBusy(false);
        if (data.chat && data.messages) {
            setChatId(data.chat.id);
            setEntries(data.messages);
            const last = data.messages[data.messages.length - 1];
            if (data.supervision && last?.id && !last.error) setPending({ messageId: last.id, until: Date.now() + 180_000 });
            void loadList();
            return;
        }
        const message = Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'Falha ao gerar a resposta.';
        setEntries((cur) => [...cur, { role: 'assistant', text: message, error: true }]);
    };

    const remove = async () => {
        if (!chatId || !window.confirm('Apagar esta conversa de teste?')) return;
        await sendJson('DELETE', `${url}/testes/${chatId}`);
        const list = await loadList();
        await open(list[0]?.id ?? null);
    };

    return (
        <div className="flex h-full flex-col">
            <div className="flex items-center gap-2 border-b border-line px-6 py-2.5">
                {hasSupervision ? (
                    <Button variant={showPanel ? 'secondary' : 'ghost'} size="sm" className="order-last ml-auto" onClick={() => togglePanel(!showPanel)} title="Mostrar ou esconder as revisões">
                        <BadgeCheck className={cn('size-4', pending && 'animate-pulse')} /> Supervisão{reviews.length > 0 ? ` (${reviews.length})` : ''}
                    </Button>
                ) : null}
                <Select className="h-8 max-w-sm flex-1 text-[13px]" value={chatId ?? ''} onChange={(e) => void open(e.target.value || null)}>
                    <option value="">Nova conversa</option>
                    {chats.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.title} · {c.count} msgs · {dateTime(c.updatedAt)}
                        </option>
                    ))}
                </Select>
                <Button variant="ghost" size="sm" onClick={() => void open(null)} disabled={chatId === null && entries.length === 0}>
                    <Plus className="size-4" /> Nova
                </Button>
                {chatCost > 0 ? (
                    <span className="text-xs whitespace-nowrap text-muted" title={`respostas ${usd(repliesCost)} · supervisão ${usd(chatCost - repliesCost)}`}>
                        Custo da conversa: <b className="font-medium text-fg">{usd(chatCost)}</b>
                    </span>
                ) : null}
                {chatId ? (
                    <IconButton label="Apagar conversa" onClick={() => void remove()} className="border-0">
                        <Trash2 className="size-4" />
                    </IconButton>
                ) : null}
            </div>
            <div className="flex min-h-0 flex-1">
            <div className="flex min-w-0 flex-1 flex-col">
            <div className="scroll-thin flex-1 space-y-3 overflow-y-auto px-6 py-6">
                {entries.length === 0 ? (
                    <div className="flex h-full flex-col items-center justify-center text-center">
                        <AgentAvatar shape={agent.shape} color={agent.color} size={72} />
                        <p className="mt-4 max-w-sm text-sm text-muted">Converse com o rascunho de {agent.name} como se fosse um cliente. Nada aqui chega a clientes reais.</p>
                    </div>
                ) : null}
                {entries.map((e, i) =>
                    e.role === 'user' ? (
                        <div key={i} className="flex flex-col items-end gap-1">
                            {e.attachment ? <TestAttachmentView attachment={e.attachment} src={chatId && e.attachment.pages > 0 ? `${url}/testes/${chatId}/anexos/${i}` : null} /> : null}
                            {e.text ? <div className="max-w-[75%] rounded-3xl bg-bubble-me px-4 py-2.5 text-sm whitespace-pre-wrap text-bubble-me-fg">{e.text}</div> : null}
                        </div>
                    ) : (
                        <div key={i} className="flex flex-col items-start gap-1">
                            {e.origin === 'supervisao' ? (
                                <span className="flex items-center gap-1 px-2 text-[11px] text-faint">
                                    <BadgeCheck className="size-3" /> correção enviada por {e.from ?? 'supervisão'}
                                </span>
                            ) : null}
                            {e.reasoning ? <Reasoning text={e.reasoning} /> : null}
                            <div
                                className={cn(
                                    'max-w-[80%] rounded-3xl px-4 py-2.5 text-sm whitespace-pre-wrap',
                                    e.error ? 'bg-danger/10 text-danger' : e.stopped ? 'border border-dashed border-line text-faint italic' : e.origin === 'supervisao' ? 'border border-success/40 bg-success/5' : 'bg-bubble',
                                )}
                            >
                                {e.error ? <AlertTriangle className="mr-1.5 inline size-4" /> : null}
                                {e.text}
                            </div>
                            {e.latencyMs !== undefined ? <span className="px-2 text-[11px] text-faint">{`${ms(e.latencyMs)} · ${usd(e.costMicros ?? null)}`}</span> : null}
                            {reviews
                                .filter((r) => e.id && r.messageId === e.id)
                                .map((r) => {
                                    const verdict = r.verdict ? VERDICT[r.verdict] : null;
                                    return (
                                        <button
                                            key={r.id}
                                            type="button"
                                            onClick={() => focusReview(r.id)}
                                            title="Ver a revisão no painel da supervisão"
                                            className={cn(
                                                'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] text-muted hover:bg-surface-2',
                                                verdict?.tone === 'danger' ? 'border-danger/40' : verdict?.tone === 'warning' ? 'border-warning/40' : 'border-line',
                                            )}
                                        >
                                            <BadgeCheck className={cn('size-3', verdict?.tone === 'danger' ? 'text-danger' : verdict?.tone === 'warning' ? 'text-warning' : 'text-success')} />
                                            {r.supervisor.name.split(',')[0]} · {r.status === 'falhou' ? 'falhou' : `${verdict?.label ?? ''}${r.score !== null ? ` ${r.score}/10` : ''}`}
                                            {r.feedbacks.length > 0 ? ` · ${r.feedbacks.length} retorno${r.feedbacks.length > 1 ? 's' : ''}` : ''}
                                        </button>
                                    );
                                })}
                            {pending && e.id === pending.messageId ? (
                                <span className="flex items-center gap-1 px-2 text-[11px] text-faint">
                                    <BadgeCheck className="size-3 animate-pulse" /> revisando…
                                </span>
                            ) : null}
                        </div>
                    ),
                )}
                {busy ? (
                    <div className="flex items-center gap-2">
                        <AgentAvatar shape={agent.shape} color={agent.color} size={22} active />
                        <span className="inline-flex gap-1 rounded-3xl bg-bubble px-4 py-3">
                            {[0, 1, 2].map((d) => (
                                <span key={d} className="size-1.5 animate-bounce rounded-full bg-faint" style={{ animationDelay: `${d * 120}ms` }} />
                            ))}
                        </span>
                    </div>
                ) : null}
                <div ref={endRef} />
            </div>
            <form
                className="p-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    void send();
                }}
            >
                {file ? (
                    <div className="mb-2 inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1 text-xs">
                        {file.type === 'application/pdf' ? <FileText className="size-3.5" /> : <Paperclip className="size-3.5" />}
                        <span className="max-w-60 truncate">{file.name}</span>
                        <button
                            type="button"
                            aria-label="Remover anexo"
                            onClick={() => {
                                setFile(null);
                                if (fileRef.current) fileRef.current.value = '';
                            }}
                        >
                            <X className="size-3.5" />
                        </button>
                    </div>
                ) : null}
                <div className="flex items-end gap-2 rounded-[28px] border border-line bg-surface p-1.5 pl-1.5 shadow-soft">
                    <input ref={fileRef} type="file" hidden accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif,application/pdf" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                    <button
                        type="button"
                        aria-label="Anexar imagem ou PDF"
                        title="Anexar imagem ou PDF"
                        onClick={() => fileRef.current?.click()}
                        className="flex size-9 shrink-0 items-center justify-center rounded-full text-muted transition hover:bg-surface-2 hover:text-fg"
                    >
                        <Paperclip className="size-4" />
                    </button>
                    <textarea
                        rows={1}
                        value={draft}
                        onChange={(e) => setDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                void send();
                            }
                        }}
                        placeholder={`Mensagem para ${agent.name}`}
                        className="max-h-40 min-h-9 flex-1 resize-none bg-transparent py-2 text-sm outline-none placeholder:text-faint"
                    />
                    {busy ? (
                        <button
                            type="button"
                            onClick={stop}
                            aria-label="Parar resposta"
                            title="Parar resposta"
                            className="flex size-9 items-center justify-center rounded-full bg-bubble-me text-bubble-me-fg transition"
                        >
                            <Square className="size-3.5 fill-current" />
                        </button>
                    ) : (
                        <button
                            type="submit"
                            disabled={!draft.trim() && !file}
                            aria-label="Enviar"
                            className="flex size-9 items-center justify-center rounded-full bg-bubble-me text-bubble-me-fg transition disabled:opacity-30"
                        >
                            <ArrowUp className="size-4" />
                        </button>
                    )}
                </div>
            </form>
            </div>
            {showPanel && hasSupervision ? (
                <aside className="scroll-thin flex w-[380px] shrink-0 flex-col overflow-y-auto border-l border-line">
                    <div className="sticky top-0 z-10 flex items-center gap-2 border-b border-line bg-bg/95 px-4 py-2.5 backdrop-blur">
                        <BadgeCheck className="size-4 text-muted" />
                        <span className="flex-1 text-sm font-semibold">Supervisão desta conversa</span>
                        <IconButton label="Esconder painel" onClick={() => togglePanel(false)} className="border-0">
                            <X className="size-4" />
                        </IconButton>
                    </div>
                    <div className="space-y-4 p-4">
                        {pending ? (
                            <p className="flex items-center gap-1.5 text-xs text-muted">
                                <BadgeCheck className="size-3.5 animate-pulse" /> Revisando a última resposta…
                            </p>
                        ) : null}
                        {[...reviews].reverse().map((r) => {
                            const reviewed = entries.find((x) => x.id === r.messageId);
                            return (
                                <div
                                    key={r.id}
                                    id={`revisao-${r.id}`}
                                    className={cn('rounded-3xl border p-3 transition', focused === r.id ? 'border-accent ring-2 ring-accent/30' : 'border-line')}
                                >
                                    {reviewed ? <p className="mb-2 line-clamp-2 border-l-2 border-line pl-2 text-xs text-faint italic">{reviewed.text}</p> : null}
                                    <SupervisionReviewCard review={r} showExecution={false} />
                                </div>
                            );
                        })}
                    </div>
                </aside>
            ) : null}
            </div>
        </div>
    );
}

export function Reasoning({ text, defaultOpen = false }: { text: string; defaultOpen?: boolean }) {
    const [open, setOpen] = useState(defaultOpen);
    return (
        <div className="w-full">
            <button type="button" onClick={() => setOpen(!open)} className="inline-flex items-center gap-1.5 px-2 text-xs text-muted hover:text-fg">
                <Brain className="size-3.5" /> Raciocínio
                <ChevronDown className={cn('size-3.5 transition', open && 'rotate-180')} />
            </button>
            {open ? <div className="mt-1 rounded-2xl border border-dashed border-line px-3.5 py-2.5 text-[13px] whitespace-pre-wrap text-muted">{text}</div> : null}
        </div>
    );
}

function PromptTab({ agent, url, models, generatorModelId, canEdit }: Props & { agent: AgentDetail; url: string }) {
    const form = useForm({ instructions: agent.instructions, prompt: agent.prompt, prompt_mode: agent.promptMode });
    const [generator, setGenerator] = useState(generatorModelId ?? agent.providerModelId ?? '');
    const [generating, setGenerating] = useState(false);
    const dirty = form.data.instructions !== agent.instructions || form.data.prompt !== agent.prompt || form.data.prompt_mode !== agent.promptMode;

    useEffect(() => {
        form.setData({ instructions: agent.instructions, prompt: agent.prompt, prompt_mode: agent.promptMode });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [agent.instructions, agent.prompt, agent.promptMode]);

    const save = (then?: () => void) => form.patch(url, { preserveScroll: true, onSuccess: then });

    return (
        <div className="scroll-thin h-full overflow-y-auto">
            <div className="mx-auto max-w-3xl space-y-6 px-6 py-6">
                <section>
                    <div className="mb-2 flex items-center justify-between">
                        <h3 className="text-sm font-semibold">Instruções</h3>
                        <Segmented
                            value={form.data.prompt_mode}
                            onChange={(v) => form.setData('prompt_mode', v)}
                            options={[
                                { value: 'gerado', label: 'Gerar prompt com IA' },
                                { value: 'manual', label: 'Escrever à mão' },
                            ]}
                        />
                    </div>
                    <p className="mb-3 text-[13px] text-muted">
                        {form.data.prompt_mode === 'gerado'
                            ? 'Descreva em poucas linhas o que o agente faz. A IA escreve o prompt completo considerando os outros agentes e as ferramentas.'
                            : 'Você escreve o prompt inteiro. O sistema só acrescenta o contrato de saída (etapas e passagens de vez) na execução.'}
                    </p>
                    <Textarea
                        rows={6}
                        disabled={!canEdit}
                        value={form.data.instructions}
                        invalid={!!form.errors.instructions}
                        onChange={(e) => form.setData('instructions', e.target.value)}
                        placeholder="Ex.: Recebe o cliente, descobre se a conta de luz é residencial ou empresarial e passa para Qualificação com o consumo médio."
                    />
                </section>

                {form.data.prompt_mode === 'gerado' && canEdit ? (
                    <section className="flex flex-wrap items-end gap-3 rounded-3xl bg-surface-2 p-4">
                        <Field label="Modelo que gera o prompt">
                            <Select value={generator} onChange={(e) => setGenerator(e.target.value)} className="min-w-64 bg-surface">
                                <option value="">Escolha um modelo</option>
                                {models.map((m) => (
                                    <option key={m.id} value={m.id}>
                                        {m.label} · {m.connection}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Button
                            disabled={!generator || generating}
                            onClick={() => {
                                const run = () => {
                                    setGenerating(true);
                                    router.post(`${url}/gerar-prompt`, { generator_model_id: generator }, { preserveScroll: true, onFinish: () => setGenerating(false) });
                                };
                                dirty ? save(run) : run();
                            }}
                        >
                            <Sparkles className={cn('size-4', generating && 'animate-spin')} /> {generating ? 'Gerando...' : agent.prompt ? 'Gerar de novo' : 'Gerar prompt'}
                        </Button>
                    </section>
                ) : null}

                {agent.promptOutdated ? (
                    <p className="flex items-center gap-2 rounded-2xl bg-warning/12 px-4 py-3 text-sm text-warning">
                        <AlertTriangle className="size-4" /> O fluxo mudou desde que este prompt foi gerado. Gere de novo para incluir os novos vizinhos e etapas.
                    </p>
                ) : null}

                <section>
                    <h3 className="mb-2 text-sm font-semibold">Prompt do agente</h3>
                    <Textarea
                        rows={18}
                        disabled={!canEdit}
                        className="font-mono text-[13px]"
                        value={form.data.prompt}
                        invalid={!!form.errors.prompt}
                        onChange={(e) => form.setData('prompt', e.target.value)}
                        placeholder={form.data.prompt_mode === 'gerado' ? 'O prompt gerado aparece aqui. Você pode ajustá-lo antes de publicar.' : 'Você é...'}
                    />
                </section>

                {canEdit ? (
                    <div className="sticky bottom-0 flex justify-end gap-2 bg-surface/80 py-3 backdrop-blur">
                        <Button
                            variant="ghost"
                            disabled={!dirty}
                            onClick={() => form.setData({ instructions: agent.instructions, prompt: agent.prompt, prompt_mode: agent.promptMode })}
                        >
                            Descartar
                        </Button>
                        <Button disabled={!dirty || form.processing} onClick={() => save()}>
                            Salvar rascunho
                        </Button>
                    </div>
                ) : null}
            </div>
        </div>
    );
}

function ConfigTab({ agent, url, models, tools: allTools, efforts, canEdit, agents }: Props & { agent: AgentDetail; url: string }) {
    const supervisor = agent.kind === 'supervisao';
    // O especialista em modelos não usa ferramentas: tudo o que ele precisa vem no material da verificação.
    const tools = agent.supervision?.nivel === 'especialista_modelos' ? [] : supervisor ? allTools.filter((t) => SUPERVISION_TOOLS.includes(t.key)) : allTools;
    const serviceAgents = agents.filter((a) => a.kind !== 'supervisao');
    const supervisorAgents = agents.filter((a) => a.kind === 'supervisao' && a.level === 'supervisor' && a.id !== agent.id);
    const expert = agent.supervision?.nivel === 'especialista_modelos';
    const initial = useMemo(
        () => ({
            name: agent.name,
            role: agent.role,
            avatar_shape: agent.shape,
            avatar_color: agent.color,
            provider_model_id: agent.providerModelId ?? '',
            fallback_model_id: agent.fallbackModelId ?? '',
            effort: agent.effort ?? '',
            show_reasoning: agent.showReasoning,
            max_output_tokens: agent.maxOutputTokens,
            tools: agent.tools,
            supervision:
                agent.supervision ??
                ({ nivel: 'supervisor', supervisiona: [], amostragem: 100, corrigir_cliente: true, ajustar_atendente: false, ajustes_por_dia: 2, sugerir_modelo: false, permissoes: [], relatorio: 'diario', repeticao: 3 } as SupervisionSettings),
        }),
        [agent],
    );
    const form = useForm(initial);
    const model = models.find((m) => m.id === form.data.provider_model_id);

    return (
        <div className="scroll-thin h-full overflow-y-auto">
            <form
                className="mx-auto max-w-3xl space-y-8 px-6 py-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform(({ supervision, ...d }) => ({
                        ...d,
                        provider_model_id: d.provider_model_id || null,
                        fallback_model_id: d.fallback_model_id || null,
                        effort: d.effort || null,
                        ...(supervisor ? { supervision } : {}),
                    }));
                    form.patch(url, { preserveScroll: true });
                }}
            >
                <fieldset disabled={!canEdit} className="space-y-8">
                    <section className="grid gap-4 sm:grid-cols-2">
                        <Field label="Nome" error={form.errors.name}>
                            <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                        </Field>
                        <Field label="Papel (uma frase)" error={form.errors.role}>
                            <Input value={form.data.role} onChange={(e) => form.setData('role', e.target.value)} placeholder="Recebe e classifica o cliente" />
                        </Field>
                    </section>

                    <AvatarPicker
                        shape={form.data.avatar_shape}
                        color={form.data.avatar_color}
                        onChange={(shape, color) => form.setData({ ...form.data, avatar_shape: shape, avatar_color: color })}
                    />

                    {expert ? (
                        <section className="space-y-4">
                            <h3 className="text-sm font-semibold">Verificação de modelos</h3>
                            <p className="-mt-2 text-[13px] text-muted">
                                {agent.name} confere o modelo de todos os agentes: se está habilitado e disponível, se aceita as ferramentas e o formato de resposta, se a
                                contingência serve, os erros e respostas cortadas do período e se o custo combina com o papel. O resultado aparece em Gestão, na aba
                                Relatórios.
                            </p>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Verificação periódica">
                                    <Select
                                        value={form.data.supervision.relatorio}
                                        onChange={(e) => form.setData('supervision', { ...form.data.supervision, relatorio: e.target.value as SupervisionSettings['relatorio'] })}
                                    >
                                        <option value="diario">Diária (uso das últimas 24 horas)</option>
                                        <option value="semanal">Semanal (uso dos últimos 7 dias)</option>
                                        <option value="desligado">Desligada (só quando você pedir)</option>
                                    </Select>
                                </Field>
                                <label className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                                    <span>
                                        Pode propor troca de modelo
                                        <span className="block text-xs text-muted">Com o motivo e os preços dos dois modelos. Só muda se você aprovar em Gestão.</span>
                                    </span>
                                    <Switch
                                        checked={form.data.supervision.sugerir_modelo}
                                        label="Pode propor troca de modelo"
                                        onChange={(v) => form.setData('supervision', { ...form.data.supervision, sugerir_modelo: v })}
                                    />
                                </label>
                            </div>
                        </section>
                    ) : supervisor ? (
                        <section className="space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <h3 className="text-sm font-semibold">{form.data.supervision.nivel === 'gerente' ? 'Gestão' : 'Supervisão'}</h3>
                                <Segmented<Level>
                                    value={form.data.supervision.nivel}
                                    onChange={(v) => form.setData('supervision', { ...form.data.supervision, nivel: v, supervisiona: [] })}
                                    options={[
                                        { value: 'supervisor', label: 'Supervisor' },
                                        { value: 'gerente', label: 'Gerente' },
                                    ]}
                                />
                            </div>
                            <p className="-mt-2 text-[13px] text-muted">
                                {form.data.supervision.nivel === 'gerente'
                                    ? `${agent.name} cuida dos supervisores abaixo: revisa o trabalho deles, escreve relatórios da operação e propõe mudanças no sistema. Toda proposta espera a sua aprovação em Gestão.`
                                    : `Depois de cada turno em que um destes agentes trabalhar, ${agent.name} revisa o atendimento, dá retornos (broncas, sugestões, elogios) e, se precisar, corrige a informação com o cliente.`}
                            </p>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {(form.data.supervision.nivel === 'gerente' ? supervisorAgents : serviceAgents).map((a) => {
                                    const on = form.data.supervision.supervisiona.includes(a.id);
                                    return (
                                        <label
                                            key={a.id}
                                            className={cn(
                                                'flex cursor-pointer items-center gap-3 rounded-2xl border p-3 transition',
                                                on ? 'border-accent bg-accent/5' : 'border-line hover:bg-surface-2',
                                            )}
                                        >
                                            <input
                                                type="checkbox"
                                                className="size-4 accent-[var(--accent)]"
                                                checked={on}
                                                onChange={() =>
                                                    form.setData('supervision', {
                                                        ...form.data.supervision,
                                                        supervisiona: on
                                                            ? form.data.supervision.supervisiona.filter((id) => id !== a.id)
                                                            : [...form.data.supervision.supervisiona, a.id],
                                                    })
                                                }
                                            />
                                            <AgentAvatar shape={a.shape} color={a.color} size={28} />
                                            <span className="min-w-0">
                                                <span className="block truncate text-sm font-medium">{a.name}</span>
                                                <span className="block truncate text-xs text-muted">{a.role || 'Sem descrição'}</span>
                                            </span>
                                        </label>
                                    );
                                })}
                                {(form.data.supervision.nivel === 'gerente' ? supervisorAgents : serviceAgents).length === 0 ? (
                                    <p className="text-[13px] text-muted">
                                        {form.data.supervision.nivel === 'gerente' ? 'Nenhum supervisor ainda.' : 'Nenhum agente de atendimento ainda.'}
                                    </p>
                                ) : null}
                            </div>
                            {form.errors['supervision.supervisiona' as keyof typeof form.errors] ? (
                                <p className="text-[13px] text-danger">{form.errors['supervision.supervisiona' as keyof typeof form.errors]}</p>
                            ) : null}
                            {form.data.supervision.nivel === 'gerente' ? (
                                <>
                                    <div>
                                        <h4 className="mb-2 text-[13px] font-medium">O que pode propor (sempre com a sua aprovação)</h4>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {PERMISSIONS.map((perm) => {
                                                const on = form.data.supervision.permissoes.includes(perm.key);
                                                return (
                                                    <label
                                                        key={perm.key}
                                                        className={cn(
                                                            'flex cursor-pointer gap-3 rounded-2xl border p-3 transition',
                                                            on ? 'border-accent bg-accent/5' : 'border-line hover:bg-surface-2',
                                                        )}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            className="mt-0.5 size-4 accent-[var(--accent)]"
                                                            checked={on}
                                                            onChange={() =>
                                                                form.setData('supervision', {
                                                                    ...form.data.supervision,
                                                                    permissoes: on
                                                                        ? form.data.supervision.permissoes.filter((k) => k !== perm.key)
                                                                        : [...form.data.supervision.permissoes, perm.key],
                                                                })
                                                            }
                                                        />
                                                        <span>
                                                            <span className="block text-sm font-medium">{perm.label}</span>
                                                            <span className="block text-xs text-muted">{perm.description}</span>
                                                        </span>
                                                    </label>
                                                );
                                            })}
                                        </div>
                                    </div>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <Field label="Relatório periódico">
                                            <Select
                                                value={form.data.supervision.relatorio}
                                                onChange={(e) =>
                                                    form.setData('supervision', { ...form.data.supervision, relatorio: e.target.value as SupervisionSettings['relatorio'] })
                                                }
                                            >
                                                <option value="diario">Diário (últimas 24 horas)</option>
                                                <option value="semanal">Semanal (últimos 7 dias)</option>
                                                <option value="desligado">Desligado</option>
                                            </Select>
                                        </Field>
                                        <Field label="Analisar quando um agente levar N broncas em 7 dias" hint="0 desliga a análise por erro repetido.">
                                            <Input
                                                inputMode="numeric"
                                                value={form.data.supervision.repeticao}
                                                onChange={(e) =>
                                                    form.setData('supervision', {
                                                        ...form.data.supervision,
                                                        repeticao: Math.min(20, Number(e.target.value.replace(/\D/g, '')) || 0),
                                                    })
                                                }
                                            />
                                        </Field>
                                    </div>
                                </>
                            ) : (
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field label="Revisar quantos turnos (%)" hint="100% revisa todos; menos que isso sorteia, para gastar menos.">
                                        <Input
                                            inputMode="numeric"
                                            value={form.data.supervision.amostragem}
                                            onChange={(e) =>
                                                form.setData('supervision', {
                                                    ...form.data.supervision,
                                                    amostragem: Math.min(100, Math.max(1, Number(e.target.value.replace(/\D/g, '')) || 1)),
                                                })
                                            }
                                        />
                                    </Field>
                                    <label className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                                        <span>
                                            Pode corrigir o cliente
                                            <span className="block text-xs text-muted">Envia a correção quando o cliente recebeu informação errada.</span>
                                        </span>
                                        <Switch
                                            checked={form.data.supervision.corrigir_cliente}
                                            label="Pode corrigir o cliente"
                                            onChange={(v) => form.setData('supervision', { ...form.data.supervision, corrigir_cliente: v })}
                                        />
                                    </label>
                                    <label className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                                        <span>
                                            Pode ajustar o prompt dos atendentes
                                            <span className="block text-xs text-muted">
                                                Quando o mesmo erro se repete em outra conversa, troca o trecho do prompt e publica sozinho. Trechos entre [FIXO] e [/FIXO] ficam protegidos; você pode desfazer na aba Retornos.
                                            </span>
                                        </span>
                                        <Switch
                                            checked={form.data.supervision.ajustar_atendente}
                                            label="Pode ajustar o prompt dos atendentes"
                                            onChange={(v) => form.setData('supervision', { ...form.data.supervision, ajustar_atendente: v })}
                                        />
                                    </label>
                                    <label className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                                        <span>
                                            Pode sugerir outro modelo para os atendentes
                                            <span className="block text-xs text-muted">
                                                Nas reuniões que conduz, propõe a troca com o motivo e o efeito no custo. Só muda se você aprovar em Gestão.
                                            </span>
                                        </span>
                                        <Switch
                                            checked={form.data.supervision.sugerir_modelo}
                                            label="Pode sugerir outro modelo para os atendentes"
                                            onChange={(v) => form.setData('supervision', { ...form.data.supervision, sugerir_modelo: v })}
                                        />
                                    </label>
                                    {form.data.supervision.ajustar_atendente ? (
                                        <Field label="Ajustes por dia em cada atendente" hint="De 1 a 5.">
                                            <Input
                                                inputMode="numeric"
                                                value={form.data.supervision.ajustes_por_dia}
                                                onChange={(e) =>
                                                    form.setData('supervision', {
                                                        ...form.data.supervision,
                                                        ajustes_por_dia: Math.min(5, Math.max(1, Number(e.target.value.replace(/\D/g, '')) || 1)),
                                                    })
                                                }
                                            />
                                        </Field>
                                    ) : null}
                                </div>
                            )}
                        </section>
                    ) : null}

                    <section className="space-y-4">
                        <h3 className="text-sm font-semibold">Modelo</h3>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="Modelo principal" error={form.errors.provider_model_id}>
                                <ModelSelect models={models} value={form.data.provider_model_id} onChange={(v) => form.setData('provider_model_id', v)} />
                            </Field>
                            <Field label="Contingência (se o principal falhar)" error={form.errors.fallback_model_id}>
                                <ModelSelect models={models} value={form.data.fallback_model_id} onChange={(v) => form.setData('fallback_model_id', v)} empty="Nenhum" />
                            </Field>
                        </div>
                        {models.length === 0 ? <p className="text-[13px] text-warning">Nenhum modelo habilitado. Habilite modelos em Provedores e modelos.</p> : null}
                        {model && !model.priced ? <p className="text-[13px] text-muted">Este modelo não tem preço cadastrado: o custo das chamadas fica desconhecido.</p> : null}
                        {model?.capabilities.effort ? (
                            <Field label="Esforço de raciocínio">
                                <Segmented
                                    value={form.data.effort}
                                    onChange={(v) => form.setData('effort', v)}
                                    options={[{ value: '', label: 'Padrão' }, ...efforts.map((e) => ({ value: e, label: EFFORT_LABEL[e] ?? e }))]}
                                />
                            </Field>
                        ) : null}
                        <div className="grid gap-4 sm:grid-cols-2">
                            <label className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-sm">
                                <span>
                                    Mostrar raciocínio nas execuções
                                    <span className="block text-xs text-muted">Resumo do raciocínio, quando o modelo oferece.</span>
                                </span>
                                <Switch checked={form.data.show_reasoning} label="Mostrar raciocínio" onChange={(v) => form.setData('show_reasoning', v)} />
                            </label>
                            <Field label="Máximo de tokens por resposta" error={form.errors.max_output_tokens}>
                                <Input
                                    inputMode="numeric"
                                    value={form.data.max_output_tokens}
                                    onChange={(e) => form.setData('max_output_tokens', Number(e.target.value.replace(/\D/g, '')) || 0)}
                                />
                            </Field>
                        </div>
                    </section>

                    {tools.length > 0 ? (
                        <section>
                            <h3 className="mb-3 text-sm font-semibold">Ferramentas</h3>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {tools.map((t) => {
                                    const on = form.data.tools.includes(t.key);
                                    return (
                                        <label
                                            key={t.key}
                                            className={cn(
                                                'flex cursor-pointer gap-3 rounded-2xl border p-3 transition',
                                                on ? 'border-accent bg-accent/5' : 'border-line hover:bg-surface-2',
                                            )}
                                        >
                                            <input
                                                type="checkbox"
                                                className="mt-0.5 size-4 accent-[var(--accent)]"
                                                checked={on}
                                                onChange={() => form.setData('tools', on ? form.data.tools.filter((k) => k !== t.key) : [...form.data.tools, t.key])}
                                            />
                                            <span>
                                                <span className="block text-sm font-medium">{t.label}</span>
                                                <span className="block text-xs text-muted">{t.description}</span>
                                            </span>
                                        </label>
                                    );
                                })}
                            </div>
                            {model && !model.capabilities.tools && form.data.tools.length > 0 ? (
                                <p className="mt-2 text-[13px] text-warning">O modelo escolhido não aceita ferramentas: elas não serão enviadas.</p>
                            ) : null}
                        </section>
                    ) : null}
                </fieldset>

                {canEdit ? (
                    <div className="sticky bottom-0 flex justify-end gap-2 bg-surface/80 py-3 backdrop-blur">
                        <Button type="button" variant="ghost" disabled={!form.isDirty} onClick={() => form.reset()}>
                            Descartar
                        </Button>
                        <Button type="submit" disabled={!form.isDirty || form.processing}>
                            Salvar rascunho
                        </Button>
                    </div>
                ) : null}
            </form>
        </div>
    );
}

function FeedbackTab({ agent, url, canEdit }: { agent: AgentDetail; url: string; canEdit: boolean }) {
    const supervisor = agent.kind === 'supervisao';
    return (
        <div className="scroll-thin h-full overflow-y-auto">
            <div className="mx-auto max-w-3xl space-y-3 px-6 py-6">
                <p className="text-[13px] text-muted">
                    {supervisor
                        ? `Retornos que ${agent.name} deu e recebeu. Os recebidos da gerência (broncas e sugestões ativas) entram nas próximas revisões dele.`
                        : `O que a supervisão disse a ${agent.name}. Broncas e sugestões ativas (as ${8} mais recentes) entram no contexto dele em todo atendimento; arquive as que já foram absorvidas.`}
                </p>
                {agent.promptEdits.length > 0 ? <PromptEdits edits={agent.promptEdits} url={url} canEdit={canEdit} /> : null}
                {agent.feedbacks.length === 0 ? <p className="py-10 text-center text-sm text-muted">Nenhum retorno ainda.</p> : null}
                {agent.feedbacks.map((f) => (
                    <FeedbackCard key={f.id} feedback={f} url={url} canEdit={canEdit} />
                ))}
            </div>
        </div>
    );
}

function FeedbackCard({ feedback: f, url, canEdit }: { feedback: Feedback; url: string; canEdit: boolean }) {
    const { tenant } = usePage().props;
    const [editing, setEditing] = useState(false);
    return (
                    <article className={cn('rounded-2xl border border-line p-4', !f.active && !editing && 'opacity-60')}>
                        <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
                            <Badge tone={FEEDBACK_TONE[f.kind]}>{FEEDBACK_LABEL[f.kind]}</Badge>
                            <span>
                                {f.from} → {f.to}
                            </span>
                            <span>· {dateTime(f.createdAt)}</span>
                            {!f.active && f.kind !== 'elogio' ? <Badge>arquivado</Badge> : null}
                            <span className="flex-1" />
                            {f.executionId ? (
                                <Link href={`/painel/${tenant!.slug}/execucoes/${f.executionId}`} className="text-accent hover:underline">
                                    ver atendimento
                                </Link>
                            ) : null}
                            {f.editedBy ? <span>· editado por {f.editedBy}</span> : null}
                            {canEdit && !editing ? (
                                <button type="button" className="hover:text-fg" onClick={() => setEditing(true)}>
                                    editar
                                </button>
                            ) : null}
                            {canEdit && f.kind !== 'elogio' ? (
                                <button type="button" className="hover:text-fg" onClick={() => router.post(`${url}/retornos/${f.id}/alternar`, {}, { preserveScroll: true })}>
                                    {f.active ? 'arquivar' : 'reativar'}
                                </button>
                            ) : null}
                        </div>
                        {editing ? (
                            <FeedbackEditForm
                                id={f.id}
                                kind={f.kind}
                                text={f.text}
                                onCancel={() => setEditing(false)}
                                onSaved={() => {
                                    setEditing(false);
                                    router.reload();
                                }}
                            />
                        ) : (
                            <p className="mt-2 text-sm whitespace-pre-wrap">{f.text}</p>
                        )}
                    </article>
    );
}

const EDIT_LABEL: Record<PromptEdit['status'], string> = { aplicado: 'aplicado', recusado: 'recusado pelo sistema', desfeito: 'desfeito' };

function PromptEdits({ edits, url, canEdit }: { edits: PromptEdit[]; url: string; canEdit: boolean }) {
    const [showRefused, setShowRefused] = useState(false);
    const refused = edits.filter((e) => e.status === 'recusado').length;
    const visible = showRefused ? edits : edits.filter((e) => e.status !== 'recusado');
    return (
        <section className="space-y-3 pb-3">
            <div className="flex items-center gap-2">
                <h3 className="text-sm font-semibold">Ajustes da supervisão no prompt</h3>
                <span className="flex-1" />
                {refused > 0 ? (
                    <button type="button" className="text-xs text-muted hover:text-fg" onClick={() => setShowRefused(!showRefused)}>
                        {showRefused ? 'esconder recusados' : `ver ${refused} recusado${refused > 1 ? 's' : ''}`}
                    </button>
                ) : null}
            </div>
            {visible.length === 0 ? <p className="text-xs text-muted">Nenhum ajuste aplicado.</p> : null}
            {visible.map((e) => (
                <PromptEditCard key={e.id} edit={e} url={url} canEdit={canEdit} />
            ))}
        </section>
    );
}

function PromptEditCard({ edit: e, url, canEdit }: { edit: PromptEdit; url: string; canEdit: boolean }) {
    const { tenant } = usePage().props;
    const [editing, setEditing] = useState(false);
    const form = useForm({ after: e.after });
    const save = () =>
        form.patch(`${url}/ajustes/${e.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    return (
                <article className={cn('rounded-2xl border border-line p-4', e.status !== 'aplicado' && 'opacity-70')}>
                    <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
                        <Badge tone={e.status === 'aplicado' ? 'success' : e.status === 'recusado' ? 'warning' : undefined}>{EDIT_LABEL[e.status]}</Badge>
                        <span>
                            {e.from} → {e.to}
                            {e.version ? ` · versão ${e.version}` : ''}
                        </span>
                        <span>· {dateTime(e.createdAt)}</span>
                        {e.revertedBy ? <span>· desfeito por {e.revertedBy}</span> : null}
                        {e.editedBy ? <span>· editado por {e.editedBy}</span> : null}
                        <span className="flex-1" />
                        {e.executionId ? (
                            <Link href={`/painel/${tenant!.slug}/execucoes/${e.executionId}`} className="text-accent hover:underline">
                                ver atendimento
                            </Link>
                        ) : null}
                        {canEdit && e.status === 'aplicado' && !editing ? (
                            <button
                                type="button"
                                className="hover:text-fg"
                                onClick={() => {
                                    form.setData('after', e.after);
                                    form.clearErrors();
                                    setEditing(true);
                                }}
                            >
                                editar
                            </button>
                        ) : null}
                        {canEdit && e.status === 'aplicado' ? (
                            <button
                                type="button"
                                className="hover:text-fg"
                                onClick={() => confirm('Desfazer o ajuste e voltar ao prompt anterior?') && router.post(`${url}/ajustes/${e.id}/desfazer`, {}, { preserveScroll: true })}
                            >
                                desfazer
                            </button>
                        ) : null}
                    </div>
                    {e.reason ? <p className="mt-2 text-xs text-muted">{e.reason}</p> : null}
                    <div className="mt-2 grid gap-2 sm:grid-cols-2">
                        <p className="rounded-xl bg-danger/10 p-2 text-xs whitespace-pre-wrap">{e.before}</p>
                        {editing ? (
                            <div className="space-y-2">
                                <Textarea rows={6} className="text-xs" value={form.data.after} onChange={(ev) => form.setData('after', ev.target.value)} invalid={!!form.errors.after} />
                                {form.errors.after ? <p className="text-xs text-danger">{form.errors.after}</p> : null}
                                <p className="text-xs text-muted">Salvar troca este trecho no prompt e publica uma nova versão. "Desfazer" continua voltando ao texto de antes do ajuste.</p>
                                <div className="flex gap-2">
                                    <Button size="sm" onClick={save} disabled={form.processing || form.data.after.trim() === ''}>
                                        Salvar e publicar
                                    </Button>
                                    <Button size="sm" variant="ghost" onClick={() => setEditing(false)} disabled={form.processing}>
                                        Cancelar
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <p className="rounded-xl bg-success/10 p-2 text-xs whitespace-pre-wrap">{e.after}</p>
                        )}
                    </div>
                </article>
    );
}

function VersionsTab({ agent, url, compare, canEdit }: Props & { agent: AgentDetail; url: string }) {
    return (
        <div className="scroll-thin h-full overflow-y-auto">
            <div className="mx-auto max-w-3xl space-y-4 px-6 py-6">
                {agent.versions.length === 0 ? <p className="py-10 text-center text-sm text-muted">Nenhuma versão publicada. As execuções só usam versões publicadas.</p> : null}
                <ol className="relative space-y-3 border-l border-line pl-6">
                    {agent.versions.map((v) => (
                        <li key={v.id} className="relative">
                            <span className={cn('absolute top-4 -left-[29px] size-2.5 rounded-full ring-4 ring-surface', v.current ? 'bg-success' : 'bg-faint')} />
                            <div className="rounded-2xl border border-line p-4">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-sm font-semibold">Versão {v.version}</span>
                                    {v.current ? <Badge tone="success">em uso</Badge> : null}
                                    <span className="text-xs text-muted">
                                        {dateTime(v.createdAt)} · {v.publishedBy.replace('painel:', '')} · {v.modelLabel}
                                    </span>
                                    <span className="flex-1" />
                                    <Link href={`${url}?comparar=${v.id}`} preserveScroll className="inline-flex items-center gap-1 text-xs text-accent hover:underline">
                                        <History className="size-3.5" /> comparar com o rascunho
                                    </Link>
                                    {canEdit && !v.current ? (
                                        <button
                                            type="button"
                                            className="inline-flex items-center gap-1 text-xs text-muted hover:text-fg"
                                            onClick={() =>
                                                confirm(`Copiar a versão ${v.version} para o rascunho? As alterações não publicadas serão substituídas.`) &&
                                                router.post(`${url}/versoes/${v.id}/restaurar`)
                                            }
                                        >
                                            <RotateCcw className="size-3.5" /> restaurar
                                        </button>
                                    ) : null}
                                </div>
                                {v.notes ? <p className="mt-1.5 text-sm text-muted">{v.notes}</p> : null}
                            </div>
                        </li>
                    ))}
                </ol>

                {compare ? (
                    <section className="rounded-3xl border border-line">
                        <div className="border-b border-line px-4 py-3 text-sm font-semibold">Prompt: versão {compare.version} → rascunho</div>
                        <pre className="scroll-thin max-h-[480px] overflow-auto p-3 font-mono text-[12px] leading-relaxed">
                            {compare.lines.map((l, i) => (
                                <div
                                    key={i}
                                    className={cn(
                                        'px-2 whitespace-pre-wrap',
                                        l.op === '+' && 'bg-success/12 text-success',
                                        l.op === '-' && 'bg-danger/10 text-danger line-through',
                                    )}
                                >
                                    {l.op} {l.line}
                                </div>
                            ))}
                        </pre>
                    </section>
                ) : null}
            </div>
        </div>
    );
}

function ModelSelect({ models, value, onChange, empty = 'Escolha um modelo' }: { models: ModelOption[]; value: string; onChange: (v: string) => void; empty?: string }) {
    const groups = models.reduce<Record<string, ModelOption[]>>((acc, m) => ((acc[m.connection] ??= []).push(m), acc), {});
    return (
        <Select value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{empty}</option>
            {Object.entries(groups).map(([connection, list]) => (
                <optgroup key={connection} label={connection}>
                    {list.map((m) => (
                        <option key={m.id} value={m.id}>
                            {m.label}
                        </option>
                    ))}
                </optgroup>
            ))}
        </Select>
    );
}

function AvatarPicker({ shape, color, onChange }: { shape: AgentShape; color: string; onChange: (shape: AgentShape, color: string) => void }) {
    return (
        <section>
            <h3 className="mb-3 text-sm font-semibold">Avatar</h3>
            <div className="flex flex-wrap items-center gap-2">
                {AGENT_SHAPES.map((s) => (
                    <button
                        key={s}
                        type="button"
                        title={s}
                        onClick={() => onChange(s, color)}
                        className={cn('rounded-2xl p-1.5 transition', s === shape ? 'bg-surface-3 ring-2 ring-accent' : 'hover:bg-surface-2')}
                    >
                        <AgentAvatar shape={s} color={color} size={36} />
                    </button>
                ))}
            </div>
            <div className="mt-3 flex flex-wrap gap-2">
                {AGENT_COLORS.map((c) => (
                    <button
                        key={c}
                        type="button"
                        aria-label={`Cor ${c}`}
                        onClick={() => onChange(shape, c)}
                        className={cn('size-7 rounded-full transition', c === color ? 'ring-2 ring-accent ring-offset-2 ring-offset-[var(--surface)]' : 'hover:scale-110')}
                        style={{ background: c }}
                    />
                ))}
            </div>
        </section>
    );
}

function CreateAgentDialog({ open, onClose, url, models }: { open: boolean; onClose: () => void; url: string; models: ModelOption[] }) {
    const form = useForm({
        name: '',
        role: '',
        avatar_shape: AGENT_SHAPES[Math.floor(Math.random() * AGENT_SHAPES.length)] as AgentShape,
        avatar_color: AGENT_COLORS[Math.floor(Math.random() * AGENT_COLORS.length)] as string,
        provider_model_id: '',
        instructions: '',
        kind: 'atendimento' as AgentKind,
        level: 'supervisor' as Level,
    });
    const supervisor = form.data.kind === 'supervisao';
    const manager = supervisor && form.data.level === 'gerente';
    const expert = supervisor && form.data.level === 'especialista_modelos';

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => !o && onClose()}
            title="Novo agente"
            description="Você pode ajustar tudo depois. O agente só entra em uso quando for publicado."
            className="max-w-xl"
        >
            <form
                className="space-y-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ ...d, provider_model_id: d.provider_model_id || null }));
                    form.post(url, { onSuccess: () => (form.reset(), onClose()) });
                }}
            >
                <Segmented<'atendimento' | Level>
                    value={supervisor ? form.data.level : 'atendimento'}
                    onChange={(v) => form.setData({ ...form.data, kind: v === 'atendimento' ? 'atendimento' : 'supervisao', level: v === 'atendimento' ? 'supervisor' : v })}
                    options={[
                        { value: 'atendimento', label: 'Atendimento' },
                        { value: 'supervisor', label: 'Supervisor' },
                        { value: 'gerente', label: 'Gerente' },
                        { value: 'especialista_modelos', label: 'Especialista em modelos' },
                    ]}
                />
                <p className="-mt-2 text-[13px] text-muted">
                    {expert
                        ? 'Confere periodicamente o modelo de todos os agentes: se é compatível (ferramentas, formato, limites, contingência) e se é bom para o papel e o custo. Propõe trocas, que só valem com a sua aprovação.'
                        : manager
                        ? 'Cuida dos supervisores: revisa o trabalho deles, escreve relatórios da operação e propõe mudanças (prompts, modelos, base, parâmetros, fluxo), que só valem com a sua aprovação.'
                        : supervisor
                          ? 'Não fala com o cliente no fluxo: revisa os atendimentos, dá broncas e sugestões aos agentes e corrige informações erradas.'
                          : 'Atende os clientes dentro dos fluxos, passando a vez e consultando outros agentes.'}
                </p>
                <div className="flex items-center gap-4">
                    <AgentAvatar shape={form.data.avatar_shape} color={form.data.avatar_color} size={64} />
                    <div className="flex-1 space-y-3">
                        <Field label="Nome" error={form.errors.name}>
                            <Input
                                autoFocus
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder={expert ? 'Íris, especialista em modelos' : manager ? 'Paulo, gerente da operação' : supervisor ? 'Marta, supervisora' : 'Recepção'}
                            />
                        </Field>
                    </div>
                </div>
                <Field label="Papel (uma frase)" error={form.errors.role}>
                    <Input
                        value={form.data.role}
                        onChange={(e) => form.setData('role', e.target.value)}
                        placeholder={
                            expert
                                ? 'Garante que cada agente use um modelo bom, compatível e com custo justo'
                                : supervisor
                                  ? 'Garante que os agentes informem certo e sigam as regras'
                                  : 'Recebe o cliente e descobre o que ele precisa'
                        }
                    />
                </Field>
                <AvatarPicker
                    shape={form.data.avatar_shape}
                    color={form.data.avatar_color}
                    onChange={(shape, color) => form.setData({ ...form.data, avatar_shape: shape, avatar_color: color })}
                />
                <Field label="Modelo" error={form.errors.provider_model_id} hint={models.length === 0 ? 'Nenhum modelo habilitado ainda: dá para escolher depois.' : undefined}>
                    <ModelSelect models={models} value={form.data.provider_model_id} onChange={(v) => form.setData('provider_model_id', v)} />
                </Field>
                <Field label="Instruções" error={form.errors.instructions}>
                    <Textarea
                        rows={4}
                        value={form.data.instructions}
                        onChange={(e) => form.setData('instructions', e.target.value)}
                        placeholder={
                            expert
                                ? 'Opcional: deixe em branco para usar as instruções recomendadas da função.'
                                : supervisor
                                  ? 'O que conferir nos atendimentos: prazos e preços corretos, tom, dados coletados...'
                                  : 'O que este agente deve fazer, em poucas linhas.'
                        }
                    />
                </Field>
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        <Send className="size-4" /> Criar agente
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}
