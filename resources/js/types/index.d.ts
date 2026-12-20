import type { RealtimeConfig } from '@/lib/echo';

export type Role = 'admin' | 'operador' | 'leitura';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: Role;
    canRevealPii: boolean;
    canOperate: boolean;
    isAdmin: boolean;
    twoFactorEnabled: boolean;
}

export interface TenantRef {
    slug: string;
    name: string;
}

export interface AgentAlert {
    id: string;
    agent: string;
    name: string;
    text: string;
    at: string;
    /** Análise da causa (D-152); null = aviso antigo, sem análise. */
    analysis: 'analisando' | 'pronta' | 'falhou' | null;
    /** Correções esperando aprovação. */
    pending: number;
}

export interface SharedProps {
    appName: string;
    auth: { user: AuthUser | null };
    tenants: TenantRef[];
    tenant: TenantRef | null;
    flash: { status: string | null; error: string | null; result: Record<string, unknown> | null };
    errors: Record<string, string>;
    realtime: RealtimeConfig | null;
    pendingProposals: number;
    agentAlerts: AgentAlert[];
    [key: string]: unknown;
}

declare module '@inertiajs/core' {
    interface InertiaConfig {
        sharedPageProps: SharedProps;
    }
}
