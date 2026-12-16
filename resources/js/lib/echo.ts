import { configureEcho } from '@laravel/echo-react';

/** Tempo real (Reverb): execuções ao vivo no painel (docs/AGENTES.md §9). */
export function setupEcho(): void {
    const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined;
    if (!key) return;

    configureEcho({
        broadcaster: 'reverb',
        key,
        wsHost: import.meta.env.VITE_REVERB_HOST as string,
        wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 80),
        wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
