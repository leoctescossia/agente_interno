import { useCallback, useEffect, useState } from 'react';

export type ThemeChoice = 'light' | 'dark' | 'system';

function apply(choice: ThemeChoice): void {
    const dark = choice === 'dark' || (choice === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
}

/** Tema claro, escuro ou do sistema, guardado no navegador. */
export function useTheme(): [ThemeChoice, (choice: ThemeChoice) => void] {
    const [choice, setChoice] = useState<ThemeChoice>(() => (localStorage.getItem('theme') as ThemeChoice | null) ?? 'system');

    useEffect(() => {
        apply(choice);
        if (choice !== 'system') return;
        const media = window.matchMedia('(prefers-color-scheme: dark)');
        const listener = () => apply('system');
        media.addEventListener('change', listener);
        return () => media.removeEventListener('change', listener);
    }, [choice]);

    const update = useCallback((next: ThemeChoice) => {
        localStorage.setItem('theme', next);
        setChoice(next);
    }, []);

    return [choice, update];
}
