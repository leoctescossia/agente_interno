import { Link, router, usePage } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { AgentAvatar, type AgentShape } from '@/components/AgentAvatar';
import { PageHeader, Table, Td } from '@/components/data';
import { Segmented, Select } from '@/components/ui';
import { LEVELS, type MoodHistory, MoodLine } from '@/components/Wellbeing';
import { AppLayout } from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
import { decimal, duration, type Goal, type Metrics, money, percent } from '@/lib/team';
import { GoalList } from '@/pages/Meetings/Index';

type Period = 'hoje' | '24h' | '7d' | '30d';
type Board = 'equipes' | 'atendentes' | 'supervisores' | 'gerentes';

interface Ranked {
    id: string;
    name: string;
    role: string;
    shape: string;
    color: string;
    nota: number | null;
    classificado: boolean;
    posicao: number | null;
    variacao: number | null;
    conversas: number;
    minimo: number;
    partes: { key: string; label: string; peso: number; peso_real: number | null; valor: string; pontos: number | null }[];
}

interface Props {
    period: Period;
    team: string | null;
    teams: { id: string; name: string }[];
    metrics: Metrics;
    before: Metrics;
    agents: { id: string; name: string; shape: string; color: string; metrics: Metrics }[];
    ranking: Record<Board, Ranked[]>;
    goals: Goal[];
    wellbeing: MoodHistory[];
    csatOn: boolean;
    simulator: boolean;
}

interface Kpi {
    label: string;
    help: string;
    key: keyof Metrics;
    format: (v: number | null) => string;
    /** Maior é melhor? null = sem julgamento. */
    up: boolean | null;
    note?: (m: Metrics) => string;
}

const SERVICE: Kpi[] = [
    { label: 'Tempo de espera (TME)', help: 'Da mensagem do cliente até a resposta', key: 'tme_s', format: duration, up: false, note: (m) => `${m.respostas} respostas` },
    { label: 'Tempo de atendimento (TMA)', help: 'Tempo ativo por conversa, sem as pausas do cliente acima de 30 minutos', key: 'tma_s', format: duration, up: null, note: (m) => `${m.conversas} conversas` },
    { label: 'Resolvido no 1º contato (FCR)', help: 'Atendimentos encerrados em que o cliente não voltou em 7 dias', key: 'fcr_pct', format: percent, up: true, note: (m) => `${m.resolvidas} encerrados` },
    { label: 'Satisfação (CSAT)', help: 'Notas 4 e 5 na pergunta do fim do atendimento', key: 'csat_pct', format: percent, up: true, note: (m) => `${m.csat_respostas} de ${m.csat_perguntas} responderam` },
    { label: 'Nota de qualidade', help: 'Média das revisões do supervisor, de 0 a 10', key: 'nota_media', format: decimal, up: true, note: (m) => `${m.revisoes} revisões` },
    { label: 'Erros graves', help: 'Parcela das revisões com erro grave', key: 'graves_pct', format: percent, up: false, note: (m) => `${m.graves} no período` },
];

const SALES: Kpi[] = [
    { label: 'Conversão', help: 'Conversas em que o cliente entregou tudo para a adesão', key: 'conversao_pct', format: percent, up: true, note: (m) => `${m.vendas} vendas em ${m.conversas}` },
    { label: 'Abandono', help: 'Conversas sem fim em que o cliente parou de responder há mais de 24 horas', key: 'abandono_pct', format: percent, up: false, note: (m) => `${m.abandonos} conversas` },
    { label: 'Custo por venda', help: 'Custo de IA das conversas do período dividido pelas vendas', key: 'custo_venda_micros', format: money, up: false, note: (m) => `${money(m.custo_micros)} no total` },
];

export default function PerformanceIndex({ period, team, teams, metrics, before, agents, ranking, goals, wellbeing, csatOn, simulator }: Props) {
    const { tenant, auth } = usePage().props;
    const base = `/painel/${tenant!.slug}`;
    const go = (patch: Record<string, string>) =>
        router.get(`${base}/desempenho`, Object.fromEntries(Object.entries({ periodo: period, equipe: team ?? '', ...patch }).filter(([, v]) => v !== '')), { preserveScroll: true, preserveState: true });

    return (
        <AppLayout title="Desempenho" header={<PageHeader title="Desempenho" subtitle="Índices de atendimento e de vendas, metas e classificação." />}>
            <div className="mx-auto max-w-6xl space-y-8 p-6">
                <div className="flex flex-wrap items-center gap-3">
                    <Segmented
                        value={period}
                        onChange={(v) => go({ periodo: v })}
                        options={[
                            { value: 'hoje', label: 'Hoje' },
                            { value: '24h', label: '24 horas' },
                            { value: '7d', label: '7 dias' },
                            { value: '30d', label: '30 dias' },
                        ]}
                    />
                    {teams.length > 1 ? (
                        <Select className="h-9 w-56" aria-label="Equipe" value={team ?? ''} onChange={(e) => go({ equipe: e.target.value })}>
                            <option value="">Todas as equipes</option>
                            {teams.map((t) => (
                                <option key={t.id} value={t.id}>
                                    {t.name}
                                </option>
                            ))}
                        </Select>
                    ) : null}
                    {simulator ? <span className="text-xs text-muted">Inclui as conversas do simulador.</span> : null}
                </div>

                {metrics.conversas === 0 && metrics.revisoes === 0 ? <p className="rounded-3xl border border-dashed border-line p-8 text-center text-sm text-muted">Nenhum atendimento neste período. Escolha um período maior.</p> : null}

                <Tiles title="Atendimento" items={SERVICE} now={metrics} before={before} />
                {!csatOn ? (
                    <p className="-mt-5 text-xs text-muted">
                        A pergunta de satisfação está desligada.{' '}
                        {auth.user?.isAdmin ? (
                            <Link href={`${base}/configuracoes`} className="text-accent hover:underline">
                                Ligar em Configurações
                            </Link>
                        ) : null}
                    </p>
                ) : null}
                <Tiles title="Vendas" items={SALES} now={metrics} before={before} />

                <div className="grid gap-6 lg:grid-cols-2">
                    <Bars
                        title="Funil"
                        subtitle="Conversas que chegaram a cada etapa"
                        rows={metrics.funil.map((s) => ({ label: s.label, value: s.total }))}
                        total={metrics.conversas}
                        empty="Sem conversas no período."
                    />
                    <Bars
                        title="Motivos de perda"
                        subtitle="Por que os atendimentos terminaram sem venda"
                        rows={Object.entries(metrics.motivos_perda)
                            .sort((a, b) => b[1] - a[1])
                            .map(([label, value]) => ({ label, value }))}
                        total={metrics.perdas}
                        empty="Nenhuma perda no período."
                    />
                </div>

                <Ranking ranking={ranking} />

                {wellbeing.length > 0 ? <MoodByDay people={wellbeing} /> : null}

                {agents.length > 0 ? (
                    <section>
                        <h2 className="mb-2 text-base font-semibold">Por atendente</h2>
                        <Table head={['Agente', 'Conversas', 'Vendas', 'Conversão', 'Nota', 'Graves', 'CSAT', 'FCR', 'TME', 'TMA']} className="rounded-3xl border border-line">
                            {agents.map((a) => (
                                <tr key={a.id}>
                                    <Td>
                                        <Link href={`${base}/agentes/${a.id}`} className="inline-flex items-center gap-2 font-medium whitespace-nowrap hover:underline">
                                            <AgentAvatar shape={a.shape as AgentShape} color={a.color} size={22} /> {a.name}
                                        </Link>
                                    </Td>
                                    {[
                                        String(a.metrics.conversas),
                                        String(a.metrics.vendas),
                                        percent(a.metrics.conversao_pct),
                                        decimal(a.metrics.nota_media),
                                        percent(a.metrics.graves_pct),
                                        percent(a.metrics.csat_pct),
                                        percent(a.metrics.fcr_pct),
                                        duration(a.metrics.tme_s),
                                        duration(a.metrics.tma_s),
                                    ].map((v, i) => (
                                        <Td key={i} className="whitespace-nowrap tabular-nums">
                                            {v}
                                        </Td>
                                    ))}
                                </tr>
                            ))}
                        </Table>
                    </section>
                ) : null}

                <section>
                    <h2 className="mb-2 text-base font-semibold">Metas</h2>
                    {goals.length > 0 ? <GoalList goals={goals} /> : <p className="text-sm text-muted">As metas são definidas na Daily das 6h e na reunião semanal.</p>}
                </section>
            </div>
        </AppLayout>
    );
}

function Tiles({ title, items, now, before }: { title: string; items: Kpi[]; now: Metrics; before: Metrics }) {
    return (
        <section>
            <h2 className="mb-3 text-base font-semibold">{title}</h2>
            <dl className="grid gap-px overflow-hidden rounded-3xl border border-line bg-line sm:grid-cols-2 lg:grid-cols-3">
                {items.map((k) => {
                    const value = now[k.key] as number | null;
                    const old = before[k.key] as number | null;
                    const delta = value !== null && old !== null ? value - old : null;
                    const good = delta === null || delta === 0 || k.up === null ? null : delta > 0 === k.up;
                    return (
                        <div key={k.label} className="bg-surface p-4">
                            <dt className="text-sm font-medium">{k.label}</dt>
                            <dd className="mt-1 flex items-baseline gap-2">
                                <span className="text-2xl font-semibold">{value === null ? <span className="text-base font-medium text-faint">sem dados</span> : k.format(value)}</span>
                                {delta !== null && delta !== 0 ? (
                                    <span className={cn('inline-flex items-center gap-0.5 text-xs font-medium', good === null ? 'text-muted' : good ? 'text-success' : 'text-danger')}>
                                        {delta > 0 ? <ArrowUp className="size-3" /> : <ArrowDown className="size-3" />}
                                        {k.format === percent ? `${decimal(Math.abs(delta))} p.p.` : k.format(Math.abs(delta))}
                                        {good === null ? null : <span className="sr-only">{good ? ' melhor' : ' pior'}</span>}
                                    </span>
                                ) : null}
                            </dd>
                            <dd className="mt-1 text-xs text-muted">{k.help}.</dd>
                            {k.note ? <dd className="mt-0.5 text-xs text-faint">{k.note(now)}</dd> : null}
                        </div>
                    );
                })}
            </dl>
        </section>
    );
}

/** Barras de uma série só: o rótulo e o valor ficam sempre escritos, e a cor não carrega informação. */
function Bars({ title, subtitle, rows, total, empty }: { title: string; subtitle: string; rows: { label: string; value: number }[]; total: number; empty: string }) {
    const max = Math.max(1, total, ...rows.map((r) => r.value));
    return (
        <section className="rounded-3xl border border-line p-5">
            <h2 className="text-base font-semibold">{title}</h2>
            <p className="text-xs text-muted">{subtitle}</p>
            {total === 0 || rows.length === 0 ? (
                <p className="py-6 text-sm text-muted">{empty}</p>
            ) : (
                <ul className="mt-4 space-y-2.5">
                    {rows.map((r) => {
                        const share = Math.round((100 * r.value) / Math.max(1, total));
                        return (
                            <li key={r.label} className="grid grid-cols-[9.5rem_minmax(0,1fr)_4.5rem] items-center gap-3 rounded-lg text-sm hover:bg-surface-2" title={`${r.label}: ${r.value} de ${total} (${share}%)`}>
                                <span className="truncate text-muted">{r.label}</span>
                                <span className="h-4">
                                    <span className="block h-full rounded-r-[4px] bg-accent" style={{ width: `${(100 * r.value) / max}%`, minWidth: r.value > 0 ? 3 : 0 }} />
                                </span>
                                <span className="text-right tabular-nums">
                                    {r.value} <span className="text-xs text-faint">{share}%</span>
                                </span>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

/** Evolução do bem-estar: um gráfico pequeno por nível, todos na mesma escala, e a tabela com os números. */
function MoodByDay({ people }: { people: MoodHistory[] }) {
    return (
        <section>
            <h2 className="text-base font-semibold">Bem-estar por dia</h2>
            <p className="mb-3 text-xs text-muted">Últimos 14 dias, de 0 a 100. São sinais medidos no trabalho, não sentimentos; o motivo de cada nível aparece ao clicar no agente, no Escritório.</p>
            <ul className="divide-y divide-line rounded-3xl border border-line">
                {people.map((p) => {
                    const levels = LEVELS.filter((l) => l.key in p.days[0]);
                    return (
                        <li key={p.id} className="p-4">
                            <h3 className="mb-2 flex items-center gap-2 text-sm font-medium">
                                <AgentAvatar shape={p.shape as AgentShape} color={p.color} size={22} /> {p.name}
                            </h3>
                            <div className="grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
                                {levels.map((l) => (
                                    <MoodLine key={l.key} days={p.days} level={l} />
                                ))}
                            </div>
                            <details className="mt-2 text-xs">
                                <summary className="cursor-pointer text-muted hover:text-fg">Ver em tabela</summary>
                                <Table head={['Dia', ...levels.map((l) => l.label)]} className="mt-2 rounded-2xl bg-surface-2">
                                    {[...p.days].reverse().map((d) => (
                                        <tr key={d.dia}>
                                            <Td>{d.dia.split('-').reverse().slice(0, 2).join('/')}</Td>
                                            {levels.map((l) => (
                                                <Td key={l.key} className="tabular-nums">
                                                    {d[l.key] ?? '—'}
                                                </Td>
                                            ))}
                                        </tr>
                                    ))}
                                </Table>
                            </details>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

const BOARDS: { value: Board; label: string }[] = [
    { value: 'equipes', label: 'Equipes' },
    { value: 'atendentes', label: 'Atendentes' },
    { value: 'supervisores', label: 'Supervisores' },
    { value: 'gerentes', label: 'Gerentes' },
];

function Ranking({ ranking }: { ranking: Record<Board, Ranked[]> }) {
    const [board, setBoard] = useState<Board>('atendentes');
    const [open, setOpen] = useState<string | null>(null);
    const rows = ranking[board];
    return (
        <section>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-base font-semibold">Classificação</h2>
                <Segmented value={board} onChange={setBoard} options={BOARDS} />
            </div>
            {rows.length === 0 ? <p className="text-sm text-muted">Ninguém neste grupo ainda.</p> : null}
            <ol className="divide-y divide-line rounded-3xl border border-line empty:hidden">
                {rows.map((r) => (
                    <li key={r.id}>
                        <button type="button" aria-expanded={open === r.id} onClick={() => setOpen(open === r.id ? null : r.id)} className="flex w-full items-center gap-3 px-4 py-3 text-left">
                            <span className="w-7 text-center text-lg font-semibold tabular-nums">{r.posicao ?? '–'}</span>
                            <AgentAvatar shape={r.shape as AgentShape} color={r.color} size={32} />
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-sm font-medium">{r.name}</span>
                                <span className="block truncate text-xs text-muted">
                                    {r.classificado ? `${r.conversas} conversas` : `${r.conversas} de ${r.minimo} conversas para entrar na classificação`}
                                </span>
                            </span>
                            {r.variacao !== null && r.variacao !== 0 ? (
                                <span className={cn('inline-flex items-center gap-0.5 text-xs font-medium', r.variacao > 0 ? 'text-success' : 'text-danger')}>
                                    {r.variacao > 0 ? <ArrowUp className="size-3" /> : <ArrowDown className="size-3" />}
                                    {decimal(Math.abs(r.variacao))}
                                </span>
                            ) : null}
                            <span className={cn('w-14 text-right text-lg font-semibold tabular-nums', !r.classificado && 'text-faint')}>{decimal(r.nota)}</span>
                            <ChevronDown className={cn('size-4 text-faint transition', open === r.id && 'rotate-180')} />
                        </button>
                        {open === r.id ? (
                            <div className="px-4 pb-4">
                                <Table head={['Índice', 'Resultado', 'Pontos (0 a 100)', 'Peso', 'Soma na nota']} className="rounded-2xl bg-surface-2">
                                    {r.partes.map((p) => (
                                        <tr key={p.key} className={p.pontos === null ? 'text-faint' : undefined}>
                                            <Td>{p.label}</Td>
                                            <Td>{p.valor}</Td>
                                            <Td className="tabular-nums">{p.pontos === null ? 'fora da conta' : decimal(p.pontos)}</Td>
                                            <Td className="tabular-nums">{percent(p.peso_real)}</Td>
                                            <Td className="tabular-nums">{p.pontos === null || p.peso_real === null ? '—' : decimal((p.pontos * p.peso_real) / 100)}</Td>
                                        </tr>
                                    ))}
                                </Table>
                                <p className="mt-2 text-xs text-muted">
                                    Índice sem dados sai da conta e os outros pesos se ajustam.
                                    {board === 'supervisores' || board === 'gerentes' ? ' Aqui vale o resultado da equipe; a nota de qualidade não entra, porque é o próprio supervisor quem dá.' : ''}
                                </p>
                            </div>
                        ) : null}
                    </li>
                ))}
            </ol>
        </section>
    );
}
