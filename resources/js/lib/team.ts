/** Tipos e rótulos das equipes (D-146 a D-149). */
export interface Person {
    id: string;
    name: string;
    role: string;
    shape: string;
    color: string;
}

export interface Metrics {
    conversas: number;
    respostas: number;
    falhas: number;
    tme_s: number | null;
    tma_s: number | null;
    nota_media: number | null;
    revisoes: number;
    graves: number;
    graves_pct: number | null;
    csat_pct: number | null;
    csat_media: number | null;
    csat_respostas: number;
    csat_perguntas: number;
    fcr_pct: number | null;
    resolvidas: number;
    vendas: number;
    conversao_pct: number | null;
    perdas: number;
    abandono_pct: number | null;
    abandonos: number;
    custo_micros: number;
    custo_venda_micros: number | null;
    funil: { key: string; label: string; total: number }[];
    motivos_perda: Record<string, number>;
}

export interface Goal {
    id: string;
    agent: string;
    label: string;
    reason: string | null;
    status: 'aberta' | 'atingida' | 'nao_atingida' | 'sem_dados';
    baseline: string;
    result: string | null;
    endsAt: string;
    meetingId: string;
}

export const GOAL: Record<Goal['status'], { label: string; tone: 'neutral' | 'success' | 'danger' | 'accent' }> = {
    aberta: { label: 'em andamento', tone: 'accent' },
    atingida: { label: 'atingida', tone: 'success' },
    nao_atingida: { label: 'não atingida', tone: 'danger' },
    sem_dados: { label: 'poucos dados', tone: 'neutral' },
};

const number = (v: number, digits = 1) => v.toLocaleString('pt-BR', { maximumFractionDigits: digits });

export function percent(v: number | null): string {
    return v === null ? '—' : `${number(v)}%`;
}

export function decimal(v: number | null): string {
    return v === null ? '—' : number(v);
}

/** Custo de IA (micro-dólares no banco). */
export function money(micros: number | null): string {
    if (micros === null) return '—';
    return `US$ ${(micros / 1_000_000).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: micros < 1_000_000 ? 3 : 2 })}`;
}

export function duration(s: number | null): string {
    if (s === null) return '—';
    if (s < 60) return `${number(s)} s`;
    const min = Math.floor(s / 60);
    if (min < 60) return `${min} min ${Math.round(s % 60)} s`;
    return `${Math.floor(min / 60)} h ${min % 60} min`;
}

/** Horário de Brasília, o das reuniões, seja qual for o relógio do navegador. */
export function clock(iso: string): string {
    return new Date(iso).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo' });
}

export function dayAndTime(iso: string): string {
    return new Date(iso).toLocaleString('pt-BR', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo' });
}
