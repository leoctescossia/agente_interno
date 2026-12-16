import { Monitor, Moon, Sun } from 'lucide-react';
import { useTheme, type ThemeChoice } from '@/lib/theme';
import { cn } from '@/lib/cn';

const OPTIONS: { value: ThemeChoice; label: string; icon: typeof Sun }[] = [
    { value: 'light', label: 'Claro', icon: Sun },
    { value: 'dark', label: 'Escuro', icon: Moon },
    { value: 'system', label: 'Sistema', icon: Monitor },
];

export function ThemeToggle({ className }: { className?: string }) {
    const [theme, setTheme] = useTheme();
    return (
        <div className={cn('inline-flex rounded-full border border-line bg-surface p-0.5', className)} role="radiogroup" aria-label="Tema">
            {OPTIONS.map(({ value, label, icon: Icon }) => (
                <button
                    key={value}
                    role="radio"
                    aria-checked={theme === value}
                    title={label}
                    onClick={() => setTheme(value)}
                    className={cn('inline-flex size-7 items-center justify-center rounded-full transition', theme === value ? 'bg-surface-3 text-fg' : 'text-faint hover:text-fg')}
                >
                    <Icon className="size-3.5" />
                </button>
            ))}
        </div>
    );
}
