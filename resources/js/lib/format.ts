/** Custos ficam em micro-USD no banco. */
export function usd(micros: number | null | undefined): string {
    if (micros === null || micros === undefined) return '—';
    const value = micros / 1_000_000;
    return value < 0.01 ? `US$ ${value.toFixed(5)}` : `US$ ${value.toFixed(4)}`;
}

export function tokens(n: number | null | undefined): string {
    if (n === null || n === undefined) return '—';
    return n >= 1000 ? `${(n / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mil` : String(n);
}

export function dateTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString('pt-BR', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export function ms(n: number): string {
    return n >= 1000 ? `${(n / 1000).toFixed(2)} s` : `${n} ms`;
}
