import { Head, Link, router, usePage } from '@inertiajs/react';
import * as Dropdown from '@radix-ui/react-dropdown-menu';
import {
    Activity,
    BadgeCheck,
    Briefcase,
    Sparkles,
    BookOpen,
    Building2,
    CalendarClock,
    Bot,
    ChevronsUpDown,
    Coins,
    Contact,
    FlaskConical,
    LogOut,
    MessagesSquare,
    Plug,
    ScrollText,
    Search,
    Send,
    Settings,
    ShieldCheck,
    Users,
    Trophy,
    Workflow,
} from 'lucide-react';
import { useEffect } from 'react';
import { AgentAlerts } from '@/components/AgentAlerts';
import { ErrorBoundary } from '@/components/ErrorBoundary';
import { ThemeToggle } from '@/components/ThemeToggle';
import { Flash } from '@/components/ui';
import { cn } from '@/lib/cn';

interface NavItem {
    label: string;
    icon: typeof Bot;
    /** Caminho dentro do tenant; ausente = tela de uma fase ainda não entregue. */
    path?: string;
    adminOnly?: boolean;
    /** Selo com um número (ex.: propostas pendentes). */
    badge?: 'pendingProposals';
}

const NAV: { title: string; items: NavItem[] }[] = [
    {
        title: 'Agentes de IA',
        items: [
            { label: 'Agentes', icon: Bot, path: 'agentes' },
            { label: 'Fluxos', icon: Workflow, path: 'fluxos' },
            { label: 'Execuções', icon: Activity, path: 'execucoes' },
            { label: 'Supervisão', icon: BadgeCheck, path: 'supervisao' },
            { label: 'Gestão', icon: Briefcase, path: 'gestao', badge: 'pendingProposals' },
            { label: 'Assistente', icon: Sparkles, path: 'assistente', adminOnly: true },
            { label: 'Simulador', icon: FlaskConical, path: 'simulador' },
        ],
    },
    {
        title: 'Equipe',
        items: [
            { label: 'Escritório', icon: Building2, path: 'escritorio' },
            { label: 'Reuniões', icon: CalendarClock, path: 'reunioes' },
            { label: 'Desempenho', icon: Trophy, path: 'desempenho' },
        ],
    },
    {
        title: 'Atendimento',
        items: [
            { label: 'Clientes', icon: Contact, path: 'clientes' },
            { label: 'Conversas', icon: MessagesSquare, path: 'conversas' },
            { label: 'Entregas', icon: Send, path: 'entregas' },
            { label: 'Base de conhecimento', icon: BookOpen, path: 'conhecimento' },
        ],
    },
    {
        title: 'Configuração',
        items: [
            { label: 'Provedores e modelos', icon: Plug, adminOnly: true, path: 'provedores' },
            { label: 'Custos', icon: Coins, path: 'custos' },
            { label: 'Usuários', icon: Users, adminOnly: true, path: 'usuarios' },
            { label: 'Auditoria', icon: ScrollText, adminOnly: true, path: 'auditoria' },
            { label: 'Configurações', icon: Settings, adminOnly: true, path: 'configuracoes' },
        ],
    },
];

export function AppLayout({ title, children, aside, header }: { title: string; children: React.ReactNode; aside?: React.ReactNode; header?: React.ReactNode }) {
    useReleaseBodyLock();
    const page = usePage();
    const { auth, tenant, tenants, flash } = page.props;
    const user = auth.user!;
    const base = tenant ? `/painel/${tenant.slug}` : '/painel';
    const current = typeof window !== 'undefined' ? window.location.pathname : '';

    return (
        <div className="flex h-full gap-3 p-3">
            <Head title={title} />
            <aside className="flex w-[264px] shrink-0 flex-col rounded-3xl border border-line bg-sidebar">
                <div className="flex items-center gap-2 p-3">
                    <TenantMenu current={tenant?.name ?? '—'} tenants={tenants} />
                </div>

                <div className="px-3">
                    <div className="flex h-9 items-center gap-2 rounded-xl bg-surface-2 px-3 text-sm text-faint">
                        <Search className="size-4" />
                        <span>Buscar</span>
                    </div>
                </div>

                <nav className="scroll-thin mt-3 flex-1 space-y-5 overflow-y-auto px-3 pb-3">
                    <Link
                        href={base}
                        className={cn(
                            'flex items-center gap-3 rounded-xl px-2.5 py-2 text-sm font-medium transition',
                            current === base ? 'bg-surface-3 text-fg' : 'text-fg hover:bg-surface-2',
                        )}
                    >
                        Início
                    </Link>
                    {NAV.map((group) => (
                        <div key={group.title}>
                            <div className="px-2.5 pb-1 text-[11px] font-semibold tracking-wide text-faint uppercase">{group.title}</div>
                            <ul className="space-y-0.5">
                                {group.items
                                    .filter((i) => !i.adminOnly || user.isAdmin)
                                    .map((item) => {
                                        const href = item.path !== undefined ? `${base}/${item.path}` : null;
                                        const Icon = item.icon;
                                        const classes = 'flex items-center gap-3 rounded-xl px-2.5 py-2 text-sm transition';
                                        return (
                                            <li key={item.label}>
                                                {href ? (
                                                    <Link
                                                        href={href}
                                                        className={cn(classes, current.startsWith(href) ? 'bg-surface-3 font-medium text-fg' : 'text-fg hover:bg-surface-2')}
                                                    >
                                                        <Icon className="size-4 text-muted" />
                                                        <span className="flex-1">{item.label}</span>
                                                        {item.badge && Number(page.props[item.badge] ?? 0) > 0 ? (
                                                            <span className="rounded-full bg-accent px-1.5 py-0.5 text-[11px] leading-none font-semibold text-white tabular-nums">
                                                                {Number(page.props[item.badge])}
                                                            </span>
                                                        ) : null}
                                                    </Link>
                                                ) : (
                                                    <span className={cn(classes, 'cursor-default text-faint')} title="Disponível nas próximas fases">
                                                        <Icon className="size-4" />
                                                        {item.label}
                                                    </span>
                                                )}
                                            </li>
                                        );
                                    })}
                            </ul>
                        </div>
                    ))}
                </nav>

                <div className="flex items-center gap-2 border-t border-line p-3">
                    <UserMenu name={user.name} email={user.email} />
                    <ThemeToggle />
                </div>
            </aside>

            <main className="flex min-w-0 flex-1 flex-col overflow-hidden rounded-3xl border border-line bg-surface">
                {header ? <div className="flex min-h-16 shrink-0 items-center gap-3 border-b border-line px-6">{header}</div> : null}
                <AgentAlerts />
                {flash.status || flash.error ? (
                    <div className="px-6 pt-4">
                        <Flash status={flash.status} error={flash.error} />
                    </div>
                ) : null}
                <div className="min-h-0 flex-1 overflow-y-auto">
                    <ErrorBoundary url={page.url}>{children}</ErrorBoundary>
                </div>
            </main>

            {aside ? <aside className="hidden w-[340px] shrink-0 overflow-y-auto rounded-3xl border border-line bg-surface xl:block">{aside}</aside> : null}
        </div>
    );
}

function initials(name: string): string {
    return name
        .split(/\s+/)
        .slice(0, 2)
        .map((p) => p[0]?.toUpperCase() ?? '')
        .join('');
}

/**
 * O Radix trava o clique da página (`pointer-events: none` no body) enquanto um diálogo ou menu está aberto.
 * Se a tela troca durante o fechamento (navegação do Inertia), o travamento às vezes fica para trás e a página
 * para de responder. Aqui ele é solto quando já não há nenhum diálogo ou menu aberto.
 */
function useReleaseBodyLock(): void {
    useEffect(() => {
        const layerOpen = () => document.querySelector('[role="dialog"][data-state="open"], [role="menu"][data-state="open"], [role="alertdialog"][data-state="open"]') !== null;
        const release = () => {
            if (document.body.style.pointerEvents === 'none' && !layerOpen()) document.body.style.pointerEvents = '';
        };
        let timer: number | undefined;
        const observer = new MutationObserver(() => {
            window.clearTimeout(timer);
            timer = window.setTimeout(release, 400);
        });
        observer.observe(document.body, { attributes: true, attributeFilter: ['style'] });
        const off = router.on('finish', () => window.setTimeout(release, 400));
        release();
        return () => {
            observer.disconnect();
            window.clearTimeout(timer);
            off();
        };
    }, []);
}

const menuContent = 'z-50 min-w-[220px] rounded-2xl border border-line bg-surface p-1.5 shadow-soft';
const menuItem = 'flex cursor-pointer items-center gap-2 rounded-xl px-3 py-2 text-sm text-fg outline-none data-[highlighted]:bg-surface-2';

function TenantMenu({ current, tenants }: { current: string; tenants: { slug: string; name: string }[] }) {
    return (
        <Dropdown.Root>
            <Dropdown.Trigger className="flex w-full items-center gap-2 rounded-xl px-2 py-1.5 text-left transition hover:bg-surface-2">
                <span className="flex size-7 items-center justify-center rounded-lg bg-bubble-me text-xs font-semibold text-bubble-me-fg">{initials(current)}</span>
                <span className="min-w-0 flex-1 truncate text-sm font-semibold">{current}</span>
                <ChevronsUpDown className="size-4 text-faint" />
            </Dropdown.Trigger>
            <Dropdown.Portal>
                <Dropdown.Content className={menuContent} align="start" sideOffset={6}>
                    <Dropdown.Label className="px-3 py-1.5 text-xs text-faint">Empresas</Dropdown.Label>
                    {tenants.map((t) => (
                        <Dropdown.Item key={t.slug} className={menuItem} onSelect={() => router.visit(`/painel/${t.slug}`)}>
                            {t.name}
                        </Dropdown.Item>
                    ))}
                </Dropdown.Content>
            </Dropdown.Portal>
        </Dropdown.Root>
    );
}

function UserMenu({ name, email }: { name: string; email: string }) {
    return (
        <Dropdown.Root>
            <Dropdown.Trigger className="flex min-w-0 flex-1 items-center gap-2 rounded-xl px-1.5 py-1 text-left transition hover:bg-surface-2">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-surface-3 text-[11px] font-semibold text-muted">{initials(name)}</span>
                <span className="truncate text-sm">{name}</span>
            </Dropdown.Trigger>
            <Dropdown.Portal>
                <Dropdown.Content className={menuContent} align="start" side="top" sideOffset={6}>
                    <div className="px-3 py-1.5 text-xs text-faint">{email}</div>
                    <Dropdown.Item className={menuItem} onSelect={() => router.visit('/seguranca/2fa')}>
                        <ShieldCheck className="size-4" /> Segurança e 2FA
                    </Dropdown.Item>
                    <Dropdown.Item className={menuItem} onSelect={() => router.post('/sair')}>
                        <LogOut className="size-4" /> Sair
                    </Dropdown.Item>
                </Dropdown.Content>
            </Dropdown.Portal>
        </Dropdown.Root>
    );
}
