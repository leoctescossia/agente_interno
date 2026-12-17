import { router, useForm, usePage } from "@inertiajs/react";
import {
    AlertCircle,
    CheckCircle2,
    CircleDashed,
    FlaskConical,
    KeyRound,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    Settings2,
    Trash2,
} from "lucide-react";
import { useMemo, useState } from "react";
import { AppLayout } from "@/layouts/AppLayout";
import { Dialog } from "@/components/Dialog";
import { Switch } from "@/components/Switch";
import { Badge, Button, Field, IconButton, Input } from "@/components/ui";
import { cn } from "@/lib/cn";
import { dateTime, ms, tokens, usd } from "@/lib/format";

type CapKey = "tools" | "vision" | "structured_output" | "reasoning" | "effort";
type PriceKey = "input" | "cached_input" | "cache_write" | "output";

interface ProviderModel {
    id: string;
    model: string;
    label: string;
    enabled: boolean;
    available: boolean;
    source: "catalogo" | "manual";
    customized: boolean;
    capabilities: Record<CapKey, boolean>;
    contextWindow: number | null;
    maxOutputTokens: number | null;
    prices: Record<PriceKey, number | null>;
}

interface Connection {
    id: string;
    name: string;
    type: string;
    typeLabel: string;
    baseUrl: string | null;
    effectiveBaseUrl: string | null;
    maskedKey: string | null;
    serverKey: boolean;
    status: "unchecked" | "ok" | "error";
    lastCheckedAt: string | null;
    lastError: string | null;
    models: ProviderModel[];
}

interface TypeOption {
    value: string;
    label: string;
    defaultBaseUrl: string | null;
    requiresBaseUrl: boolean;
    requiresApiKey: boolean;
    serverKeyEnv: string | null;
    serverKeyConfigured: boolean;
    isLocalCli: boolean;
}

interface Props {
    connections: Connection[];
    types: TypeOption[];
    capabilityLabels: Record<CapKey, string>;
}

const TYPE_HINT: Record<string, string> = {
    openai: "Modelos GPT pela Responses API.",
    anthropic: "Modelos Claude pelo SDK oficial.",
    openrouter:
        "Centenas de modelos (Gemini, Llama, DeepSeek...) com uma chave, com preços no catálogo.",
    openai_compatible:
        "OpenCode, Ollama, LM Studio, vLLM ou qualquer API no formato da OpenAI.",
    claude_code:
        "Claude Code instalado nesta máquina, com o login do seu plano. Uso pessoal; desligado em produção.",
};

export default function ProvidersIndex({
    connections,
    types,
    capabilityLabels,
}: Props) {
    const { tenant, flash } = usePage().props;
    const base = `/painel/${tenant!.slug}`;
    const [selectedId, setSelectedId] = useState<string | null>(
        connections[0]?.id ?? null,
    );
    const [editing, setEditing] = useState<Connection | "new" | null>(null);
    const selected =
        connections.find((c) => c.id === selectedId) ?? connections[0] ?? null;

    return (
        <AppLayout
            title="Provedores e modelos"
            header={
                <>
                    <h1 className="flex-1 text-base font-semibold">
                        Provedores e modelos
                    </h1>
                    <Button size="sm" onClick={() => setEditing("new")}>
                        <Plus className="size-4" /> Nova conexão
                    </Button>
                </>
            }
        >
            {connections.length === 0 ? (
                <EmptyState onCreate={() => setEditing("new")} />
            ) : (
                <div className="flex h-full min-h-0">
                    <div className="scroll-thin w-72 shrink-0 space-y-1 overflow-y-auto border-r border-line p-3">
                        {connections.map((c) => (
                            <button
                                key={c.id}
                                onClick={() => setSelectedId(c.id)}
                                className={cn(
                                    "flex w-full items-start gap-3 rounded-2xl p-3 text-left transition",
                                    selected?.id === c.id
                                        ? "bg-surface-3"
                                        : "hover:bg-surface-2",
                                )}
                            >
                                <ProviderLogo type={c.type} />
                                <span className="min-w-0 flex-1">
                                    <span className="flex items-center gap-1.5">
                                        <span className="truncate text-sm font-semibold">
                                            {c.name}
                                        </span>
                                        <StatusDot status={c.status} />
                                    </span>
                                    <span className="block truncate text-[13px] text-muted">
                                        {c.typeLabel} ·{" "}
                                        {
                                            c.models.filter((m) => m.enabled)
                                                .length
                                        }{" "}
                                        de {c.models.length} modelos ativos
                                    </span>
                                </span>
                            </button>
                        ))}
                    </div>
                    {selected ? (
                        <ConnectionDetail
                            key={selected.id}
                            connection={selected}
                            base={base}
                            capabilityLabels={capabilityLabels}
                            onEdit={() => setEditing(selected)}
                            testResult={
                                flash.result &&
                                flash.result.kind === "model_test"
                                    ? (flash.result as unknown as TestResult)
                                    : null
                            }
                        />
                    ) : null}
                </div>
            )}

            <ConnectionDialog
                open={editing !== null}
                onClose={() => setEditing(null)}
                connection={editing === "new" ? null : editing}
                types={types}
                base={base}
            />
        </AppLayout>
    );
}

function EmptyState({ onCreate }: { onCreate: () => void }) {
    return (
        <div className="flex h-full flex-col items-center justify-center p-10 text-center">
            <div className="flex size-14 items-center justify-center rounded-3xl bg-surface-2">
                <KeyRound className="size-6 text-muted" />
            </div>
            <h2 className="mt-4 text-lg font-semibold">
                Nenhum provedor conectado
            </h2>
            <p className="mt-1 max-w-sm text-sm text-muted">
                Conecte a OpenAI, a Anthropic, o OpenRouter ou um serviço
                compatível para os agentes escolherem seus modelos.
            </p>
            <Button className="mt-5" onClick={onCreate}>
                <Plus className="size-4" /> Conectar provedor
            </Button>
        </div>
    );
}

interface TestResult {
    modelId: string;
    text: string;
    reasoning: string;
    latencyMs: number;
    costMicros: number | null;
    inputTokens: number;
    outputTokens: number;
}

function ConnectionDetail({
    connection,
    base,
    capabilityLabels,
    onEdit,
    testResult,
}: {
    connection: Connection;
    base: string;
    capabilityLabels: Record<CapKey, string>;
    onEdit: () => void;
    testResult: TestResult | null;
}) {
    const [query, setQuery] = useState("");
    const [onlyEnabled, setOnlyEnabled] = useState(false);
    const [editingModel, setEditingModel] = useState<ProviderModel | null>(
        null,
    );
    const [adding, setAdding] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);

    const models = useMemo(() => {
        const q = query.trim().toLowerCase();
        return connection.models.filter(
            (m) =>
                (!onlyEnabled || m.enabled) &&
                (q === "" ||
                    m.model.toLowerCase().includes(q) ||
                    m.label.toLowerCase().includes(q)),
        );
    }, [connection.models, query, onlyEnabled]);

    const action = (key: string, fn: (done: () => void) => void) => {
        setBusy(key);
        fn(() => setBusy(null));
    };

    return (
        <div className="scroll-thin min-w-0 flex-1 overflow-y-auto">
            <div className="flex flex-wrap items-start gap-4 border-b border-line p-6">
                <ProviderLogo type={connection.type} size="lg" />
                <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-2">
                        <h2 className="text-lg font-semibold">
                            {connection.name}
                        </h2>
                        <ConnectionBadge status={connection.status} />
                    </div>
                    <p className="mt-0.5 text-sm text-muted">
                        {connection.typeLabel}
                        {connection.effectiveBaseUrl
                            ? ` · ${connection.effectiveBaseUrl}`
                            : ""}
                        {connection.serverKey
                            ? ` · chave do servidor (.env)${connection.maskedKey ? ` ${connection.maskedKey}` : ": não definida"}`
                            : connection.maskedKey
                              ? ` · chave ${connection.maskedKey}`
                              : " · sem chave"}
                    </p>
                    <p className="mt-0.5 text-xs text-faint">
                        Última verificação: {dateTime(connection.lastCheckedAt)}
                    </p>
                    {connection.lastError ? (
                        <p className="mt-2 rounded-xl bg-danger/10 px-3 py-2 text-[13px] text-danger">
                            {connection.lastError}
                        </p>
                    ) : null}
                </div>
                <div className="flex gap-2">
                    <Button
                        size="sm"
                        variant="secondary"
                        disabled={busy !== null}
                        onClick={() =>
                            action("sync", (done) =>
                                router.post(
                                    `${base}/provedores/${connection.id}/sincronizar`,
                                    {},
                                    { preserveScroll: true, onFinish: done },
                                ),
                            )
                        }
                    >
                        <RefreshCw
                            className={cn(
                                "size-4",
                                busy === "sync" && "animate-spin",
                            )}
                        />{" "}
                        Sincronizar
                    </Button>
                    <IconButton label="Editar conexão" onClick={onEdit}>
                        <Pencil className="size-4" />
                    </IconButton>
                    <IconButton
                        label="Remover conexão"
                        onClick={() => {
                            if (
                                confirm(
                                    `Remover a conexão "${connection.name}" e seus modelos?`,
                                )
                            )
                                router.delete(
                                    `${base}/provedores/${connection.id}`,
                                );
                        }}
                    >
                        <Trash2 className="size-4 text-danger" />
                    </IconButton>
                </div>
            </div>

            <div className="flex flex-wrap items-center gap-3 px-6 pt-5">
                <div className="flex h-9 min-w-56 flex-1 items-center gap-2 rounded-xl bg-surface-2 px-3">
                    <Search className="size-4 text-faint" />
                    <input
                        className="w-full bg-transparent text-sm outline-none placeholder:text-faint"
                        placeholder="Buscar modelo"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                    />
                </div>
                <label className="flex items-center gap-2 text-sm text-muted">
                    <Switch
                        checked={onlyEnabled}
                        onChange={setOnlyEnabled}
                        label="Só habilitados"
                    />{" "}
                    Só habilitados
                </label>
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setAdding(true)}
                >
                    <Plus className="size-4" /> Adicionar modelo
                </Button>
            </div>

            <ul className="space-y-2 p-6">
                {models.map((m) => (
                    <li
                        key={m.id}
                        className={cn(
                            "rounded-2xl border border-line p-4 transition",
                            m.enabled ? "bg-surface" : "bg-surface-2/50",
                        )}
                    >
                        <div className="flex flex-wrap items-center gap-3">
                            <Switch
                                checked={m.enabled}
                                label={
                                    m.enabled
                                        ? "Desabilitar modelo"
                                        : "Habilitar modelo"
                                }
                                onChange={(enabled) =>
                                    router.patch(
                                        `${base}/modelos/${m.id}`,
                                        { enabled },
                                        {
                                            preserveScroll: true,
                                            preserveState: true,
                                        },
                                    )
                                }
                            />
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="truncate text-sm font-semibold">
                                        {m.label}
                                    </span>
                                    {m.label !== m.model ? (
                                        <span className="truncate font-mono text-xs text-faint">
                                            {m.model}
                                        </span>
                                    ) : null}
                                    {!m.available ? (
                                        <Badge tone="warning">
                                            fora do catálogo
                                        </Badge>
                                    ) : null}
                                    {m.source === "manual" ? (
                                        <Badge>manual</Badge>
                                    ) : m.customized ? (
                                        <Badge>editado</Badge>
                                    ) : null}
                                </div>
                                <div className="mt-1.5 flex flex-wrap gap-1">
                                    {(Object.keys(capabilityLabels) as CapKey[])
                                        .filter((k) => m.capabilities[k])
                                        .map((k) => (
                                            <Badge key={k} tone="accent">
                                                {capabilityLabels[k]}
                                            </Badge>
                                        ))}
                                    {m.contextWindow ? (
                                        <Badge>
                                            {tokens(m.contextWindow)} de
                                            contexto
                                        </Badge>
                                    ) : null}
                                </div>
                            </div>
                            <div className="text-right text-xs text-muted">
                                {m.prices.input !== null &&
                                m.prices.output !== null ? (
                                    <>
                                        <div>
                                            US$ {m.prices.input} /{" "}
                                            {m.prices.output}
                                        </div>
                                        <div className="text-faint">
                                            {connection.type === "claude_code"
                                                ? "referência da API; no plano não é cobrado"
                                                : "entrada / saída por milhão"}
                                        </div>
                                    </>
                                ) : (
                                    <span className="text-warning">
                                        sem preço
                                    </span>
                                )}
                            </div>
                            <IconButton
                                label="Testar modelo"
                                disabled={busy !== null}
                                onClick={() =>
                                    action(m.id, (done) =>
                                        router.post(
                                            `${base}/modelos/${m.id}/testar`,
                                            {},
                                            {
                                                preserveScroll: true,
                                                onFinish: done,
                                            },
                                        ),
                                    )
                                }
                            >
                                <FlaskConical
                                    className={cn(
                                        "size-4",
                                        busy === m.id && "animate-pulse",
                                    )}
                                />
                            </IconButton>
                            <IconButton
                                label="Capacidades e preço"
                                onClick={() => setEditingModel(m)}
                            >
                                <Settings2 className="size-4" />
                            </IconButton>
                        </div>
                        {testResult && testResult.modelId === m.id ? (
                            <div className="mt-3 space-y-2 rounded-2xl bg-surface-2 p-3 text-sm">
                                {testResult.reasoning ? (
                                    <p className="text-[13px] text-muted italic">
                                        Raciocínio: {testResult.reasoning}
                                    </p>
                                ) : null}
                                <p>
                                    {testResult.text || (
                                        <span className="text-muted">
                                            (resposta vazia)
                                        </span>
                                    )}
                                </p>
                                <p className="text-xs text-faint">
                                    {ms(testResult.latencyMs)} ·{" "}
                                    {testResult.inputTokens} →{" "}
                                    {testResult.outputTokens} tokens ·{" "}
                                    {usd(testResult.costMicros)}
                                </p>
                            </div>
                        ) : null}
                    </li>
                ))}
                {models.length === 0 ? (
                    <li className="py-10 text-center text-sm text-muted">
                        Nenhum modelo. Sincronize a conexão ou adicione um
                        modelo manualmente.
                    </li>
                ) : null}
            </ul>

            <ModelDialog
                model={editingModel}
                onClose={() => setEditingModel(null)}
                base={base}
                capabilityLabels={capabilityLabels}
            />
            <AddModelDialog
                open={adding}
                onClose={() => setAdding(false)}
                url={`${base}/provedores/${connection.id}/modelos`}
            />
        </div>
    );
}

function ConnectionDialog({
    open,
    onClose,
    connection,
    types,
    base,
}: {
    open: boolean;
    onClose: () => void;
    connection: Connection | null;
    types: TypeOption[];
    base: string;
}) {
    const form = useForm({
        name: connection?.name ?? "",
        type: connection?.type ?? "openai",
        base_url: connection?.baseUrl ?? "",
        api_key: "",
        server_key: connection?.serverKey ?? false,
    });
    const type = types.find((t) => t.value === form.data.type) ?? types[0];
    const editingExisting = connection !== null;

    // Reinicia o formulário ao abrir para outra conexão.
    const [lastKey, setLastKey] = useState<string | null>(null);
    const key = open ? (connection?.id ?? "new") : null;
    if (key !== lastKey) {
        setLastKey(key);
        if (key !== null) {
            form.setData({
                name: connection?.name ?? "",
                type: connection?.type ?? "openai",
                base_url: connection?.baseUrl ?? "",
                api_key: "",
                server_key: connection?.serverKey ?? false,
            });
            form.clearErrors();
        }
    }

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onClose() };
        if (editingExisting) {
            form.transform(({ type: _type, ...rest }) => rest);
            form.put(`${base}/provedores/${connection.id}`, options);
        } else {
            form.transform((d) => d);
            form.post(`${base}/provedores`, options);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => !o && onClose()}
            title={editingExisting ? "Editar conexão" : "Nova conexão"}
            description="A chave fica cifrada no servidor e nunca é mostrada de novo."
        >
            <form className="space-y-4" onSubmit={submit}>
                {!editingExisting ? (
                    <div className="grid grid-cols-2 gap-2">
                        {types.map((t) => (
                            <button
                                type="button"
                                key={t.value}
                                onClick={() => form.setData("type", t.value)}
                                className={cn(
                                    "flex flex-col items-start gap-2 rounded-2xl border p-3 text-left transition",
                                    form.data.type === t.value
                                        ? "border-accent bg-accent/5"
                                        : "border-line hover:bg-surface-2",
                                )}
                            >
                                <ProviderLogo type={t.value} />
                                <span className="text-sm font-semibold">
                                    {t.label}
                                </span>
                                <span className="text-xs text-muted">
                                    {TYPE_HINT[t.value]}
                                </span>
                            </button>
                        ))}
                    </div>
                ) : null}
                <Field label="Nome" error={form.errors.name}>
                    <Input
                        value={form.data.name}
                        placeholder={type.label}
                        onChange={(e) => form.setData("name", e.target.value)}
                    />
                </Field>
                {type.isLocalCli ? (
                    <p className="rounded-2xl bg-surface-2 px-4 py-3 text-sm text-muted">
                        Usa o <code>claude</code> desta máquina com o login do
                        seu plano (rode <code>claude</code> uma vez no terminal
                        para entrar). Sem chave e sem endereço; uma chamada por
                        vez. Conta no limite do plano, não em créditos de API.
                    </p>
                ) : null}
                {!type.isLocalCli ? (
                    <Field
                        label={
                            type.requiresBaseUrl
                                ? "Endereço da API"
                                : "Endereço da API (opcional)"
                        }
                        error={form.errors.base_url}
                        hint={
                            type.defaultBaseUrl
                                ? `Padrão: ${type.defaultBaseUrl}`
                                : "Ex.: http://localhost:11434/v1"
                        }
                    >
                        <Input
                            value={form.data.base_url}
                            placeholder={type.defaultBaseUrl ?? "https://..."}
                            onChange={(e) =>
                                form.setData("base_url", e.target.value)
                            }
                        />
                    </Field>
                ) : null}
                {type.serverKeyEnv && !type.isLocalCli ? (
                    <div>
                        <Switch
                            checked={form.data.server_key}
                            disabled={
                                !type.serverKeyConfigured &&
                                !form.data.server_key
                            }
                            onChange={(v) => form.setData("server_key", v)}
                            label={`Usar a chave do servidor (${type.serverKeyEnv} no .env)`}
                        />
                        <p
                            className={cn(
                                "mt-1 text-xs",
                                form.errors.server_key
                                    ? "text-danger"
                                    : "text-muted",
                            )}
                        >
                            {form.errors.server_key ??
                                (type.serverKeyConfigured
                                    ? "A chave não é copiada para o banco: trocar no .env vale na hora. Vale para todas as empresas deste servidor."
                                    : `${type.serverKeyEnv} não está definida no .env deste servidor.`)}
                        </p>
                    </div>
                ) : null}
                {!form.data.server_key && !type.isLocalCli ? (
                    <Field
                        label={
                            type.requiresApiKey &&
                            !(editingExisting && !connection.serverKey)
                                ? "Chave de API"
                                : "Chave de API (opcional)"
                        }
                        error={form.errors.api_key}
                        hint={
                            editingExisting && !connection.serverKey
                                ? "Deixe em branco para manter a chave atual."
                                : undefined
                        }
                    >
                        <Input
                            type="password"
                            autoComplete="off"
                            value={form.data.api_key}
                            onChange={(e) =>
                                form.setData("api_key", e.target.value)
                            }
                        />
                    </Field>
                ) : null}
                <div className="flex justify-end gap-2 pt-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        {editingExisting
                            ? "Salvar e verificar"
                            : "Conectar e listar modelos"}
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

function ModelDialog({
    model,
    onClose,
    base,
    capabilityLabels,
}: {
    model: ProviderModel | null;
    onClose: () => void;
    base: string;
    capabilityLabels: Record<CapKey, string>;
}) {
    const form = useForm({
        label: "",
        capabilities: {} as Record<CapKey, boolean>,
        context_window: "" as string | number,
        max_output_tokens: "" as string | number,
        prices: {
            input: "",
            cached_input: "",
            cache_write: "",
            output: "",
        } as Record<PriceKey, string | number>,
    });
    const [lastId, setLastId] = useState<string | null>(null);
    if ((model?.id ?? null) !== lastId) {
        setLastId(model?.id ?? null);
        if (model) {
            form.setData({
                label: model.label,
                capabilities: { ...model.capabilities },
                context_window: model.contextWindow ?? "",
                max_output_tokens: model.maxOutputTokens ?? "",
                prices: {
                    input: model.prices.input ?? "",
                    cached_input: model.prices.cached_input ?? "",
                    cache_write: model.prices.cache_write ?? "",
                    output: model.prices.output ?? "",
                },
            });
        }
    }

    const nullable = (v: string | number) => (v === "" ? null : v);

    return (
        <Dialog
            open={model !== null}
            onOpenChange={(o) => !o && onClose()}
            title={model?.label ?? ""}
            description={model?.model}
        >
            <form
                className="space-y-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({
                        label: d.label,
                        capabilities: d.capabilities,
                        context_window: nullable(d.context_window),
                        max_output_tokens: nullable(d.max_output_tokens),
                        prices: Object.fromEntries(
                            Object.entries(d.prices).map(([k, v]) => [
                                k,
                                nullable(v),
                            ]),
                        ),
                    }));
                    form.patch(`${base}/modelos/${model!.id}`, {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
            >
                <Field label="Nome exibido" error={form.errors.label}>
                    <Input
                        value={form.data.label}
                        onChange={(e) => form.setData("label", e.target.value)}
                    />
                </Field>
                <div>
                    <div className="mb-2 text-[13px] font-medium">
                        Capacidades
                    </div>
                    <div className="grid grid-cols-2 gap-2">
                        {(Object.keys(capabilityLabels) as CapKey[]).map(
                            (k) => (
                                <label
                                    key={k}
                                    className="flex items-center justify-between gap-2 rounded-xl bg-surface-2 px-3 py-2 text-sm"
                                >
                                    {capabilityLabels[k]}
                                    <Switch
                                        checked={!!form.data.capabilities[k]}
                                        label={capabilityLabels[k]}
                                        onChange={(v) =>
                                            form.setData("capabilities", {
                                                ...form.data.capabilities,
                                                [k]: v,
                                            })
                                        }
                                    />
                                </label>
                            ),
                        )}
                    </div>
                    <p className="mt-2 text-xs text-muted">
                        Recursos desligados nunca são enviados ao modelo.
                    </p>
                </div>
                <div className="grid grid-cols-2 gap-3">
                    <Field
                        label="Janela de contexto"
                        error={form.errors.context_window}
                    >
                        <Input
                            inputMode="numeric"
                            value={form.data.context_window}
                            onChange={(e) =>
                                form.setData(
                                    "context_window",
                                    e.target.value.replace(/\D/g, ""),
                                )
                            }
                        />
                    </Field>
                    <Field
                        label="Máx. de tokens de saída"
                        error={form.errors.max_output_tokens}
                    >
                        <Input
                            inputMode="numeric"
                            value={form.data.max_output_tokens}
                            onChange={(e) =>
                                form.setData(
                                    "max_output_tokens",
                                    e.target.value.replace(/\D/g, ""),
                                )
                            }
                        />
                    </Field>
                </div>
                <div>
                    <div className="mb-2 text-[13px] font-medium">
                        Preço (US$ por milhão de tokens)
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        {(
                            [
                                ["input", "Entrada"],
                                ["output", "Saída"],
                                ["cached_input", "Leitura de cache"],
                                ["cache_write", "Escrita de cache"],
                            ] as [PriceKey, string][]
                        ).map(([k, label]) => (
                            <Field
                                key={k}
                                label={label}
                                error={
                                    (form.errors as Record<string, string>)[
                                        `prices.${k}`
                                    ]
                                }
                            >
                                <Input
                                    inputMode="decimal"
                                    value={form.data.prices[k]}
                                    onChange={(e) =>
                                        form.setData("prices", {
                                            ...form.data.prices,
                                            [k]: e.target.value.replace(
                                                ",",
                                                ".",
                                            ),
                                        })
                                    }
                                />
                            </Field>
                        ))}
                    </div>
                </div>
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        Cancelar
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        Salvar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

function AddModelDialog({
    open,
    onClose,
    url,
}: {
    open: boolean;
    onClose: () => void;
    url: string;
}) {
    const form = useForm({ model: "", label: "" });
    return (
        <Dialog
            open={open}
            onOpenChange={(o) => !o && onClose()}
            title="Adicionar modelo"
            description="Para modelos que o provedor não lista (ex.: modelos locais ou recém-lançados)."
        >
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(url, {
                        preserveScroll: true,
                        onSuccess: () => (form.reset(), onClose()),
                    });
                }}
            >
                <Field
                    label="Identificador do modelo"
                    error={form.errors.model}
                >
                    <Input
                        className="font-mono"
                        placeholder="ex.: llama3.3:70b"
                        value={form.data.model}
                        onChange={(e) => form.setData("model", e.target.value)}
                    />
                </Field>
                <Field
                    label="Nome exibido (opcional)"
                    error={form.errors.label}
                >
                    <Input
                        value={form.data.label}
                        onChange={(e) => form.setData("label", e.target.value)}
                    />
                </Field>
                <div className="flex justify-end">
                    <Button type="submit" disabled={form.processing}>
                        Adicionar
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}

function StatusDot({ status }: { status: Connection["status"] }) {
    return (
        <span
            className={cn(
                "size-2 shrink-0 rounded-full",
                status === "ok"
                    ? "bg-success"
                    : status === "error"
                      ? "bg-danger"
                      : "bg-faint",
            )}
        />
    );
}

function ConnectionBadge({ status }: { status: Connection["status"] }) {
    if (status === "ok")
        return (
            <Badge tone="success">
                <CheckCircle2 className="size-3" /> conectado
            </Badge>
        );
    if (status === "error")
        return (
            <Badge tone="danger">
                <AlertCircle className="size-3" /> com erro
            </Badge>
        );
    return (
        <Badge>
            <CircleDashed className="size-3" /> não verificado
        </Badge>
    );
}

const LOGO: Record<string, { bg: string; text: string; label: string }> = {
    openai: { bg: "#0b0b0c", text: "#ffffff", label: "AI" },
    anthropic: { bg: "#d97757", text: "#ffffff", label: "A" },
    openrouter: { bg: "#6366f1", text: "#ffffff", label: "OR" },
    openai_compatible: { bg: "#14b8a6", text: "#ffffff", label: "{ }" },
    claude_code: { bg: "#d97757", text: "#ffffff", label: ">_" },
};

function ProviderLogo({
    type,
    size = "md",
}: {
    type: string;
    size?: "md" | "lg";
}) {
    const logo = LOGO[type] ?? LOGO.openai_compatible;
    return (
        <span
            className={cn(
                "flex shrink-0 items-center justify-center rounded-2xl font-semibold",
                size === "lg" ? "size-12 text-sm" : "size-9 text-xs",
            )}
            style={{ background: logo.bg, color: logo.text }}
            aria-hidden
        >
            {logo.label}
        </span>
    );
}
