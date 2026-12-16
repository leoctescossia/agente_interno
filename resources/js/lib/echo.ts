import { configureEcho, echoIsConfigured } from '@laravel/echo-react';

/** Configuração de tempo real enviada pelo servidor (props compartilhadas `realtime`); null = sem Reverb. */
export interface RealtimeConfig {
    key: string;
    host: string;
    port: number;
    scheme: 'http' | 'https';
}

/**
 * Tempo real (Reverb): execuções ao vivo no painel (docs/AGENTES.md §9).
 * A configuração vem do servidor em tempo de execução, então a mesma imagem serve qualquer domínio.
 */
export function ensureEcho(config: RealtimeConfig | null): boolean {
    if (echoIsConfigured()) return true;
    if (!config) return false;

    configureEcho({
        broadcaster: 'reverb',
        key: config.key,
        wsHost: config.host,
        wsPort: config.port,
        wssPort: config.port,
        forceTLS: config.scheme === 'https',
        enabledTransports: ['ws', 'wss'],
    });

    return true;
}
