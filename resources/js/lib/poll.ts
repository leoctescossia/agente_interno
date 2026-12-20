import { useCallback, useEffect, useRef } from 'react';
import { sendJson } from '@/lib/http';

/**
 * Consulta `url` a cada `every` ms enquanto a aba está visível (null = parado). Devolve uma função que
 * consulta já, para quando algo avisa que mudou.
 */
export function usePoll<T>(url: string | null, every: number, onData: (data: T) => void): () => void {
    const handler = useRef(onData);
    handler.current = onData;
    const run = useRef<() => void>(() => undefined);

    useEffect(() => {
        if (url === null) return;
        let timer: number | undefined;
        let stopped = false;
        let busy = false;
        const tick = async () => {
            window.clearTimeout(timer);
            if (busy || stopped) return;
            if (!document.hidden) {
                busy = true;
                const res = await sendJson<T>('GET', url).catch(() => null);
                busy = false;
                if (res?.ok && !stopped) handler.current(res.data);
            }
            if (!stopped) timer = window.setTimeout(tick, every);
        };
        run.current = () => void tick();
        timer = window.setTimeout(tick, every);
        const onVisible = () => !document.hidden && void tick();
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            stopped = true;
            run.current = () => undefined;
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [url, every]);

    return useCallback(() => run.current(), []);
}
