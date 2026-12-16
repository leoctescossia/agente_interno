import { echo, echoIsConfigured } from '@laravel/echo-react';
import { useEffect, useRef } from 'react';

export interface ExecutionEventMessage {
    execution_id: string;
    type: string;
    seq: number | null;
    payload: Record<string, unknown>;
}

/**
 * Assina um canal privado de execuções (Reverb). Sem Reverb configurado, não faz nada:
 * a tela continua funcionando com o que foi gravado.
 */
export function useExecutionChannel(channel: string | null, onEvent: (e: ExecutionEventMessage) => void): void {
    const handler = useRef(onEvent);
    handler.current = onEvent;

    useEffect(() => {
        if (!channel || !echoIsConfigured()) return;
        const instance = echo();
        const listener = (e: ExecutionEventMessage) => handler.current(e);
        instance.private(channel).listen('.execution.updated', listener);
        return () => {
            instance.private(channel).stopListening('.execution.updated', listener);
            instance.leave(channel);
        };
    }, [channel]);
}
