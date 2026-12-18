import { forwardRef } from 'react';
import { cn } from '@/lib/cn';

type ButtonVariant = 'primary' | 'secondary' | 'ghost' | 'danger';

const VARIANTS: Record<ButtonVariant, string> = {
    primary: 'bg-bubble-me text-bubble-me-fg hover:opacity-90',
    secondary: 'bg-surface text-fg border border-line hover:bg-surface-2',
    ghost: 'text-fg hover:bg-surface-2',
    danger: 'bg-danger text-white hover:opacity-90',
};

export const Button = forwardRef<HTMLButtonElement, React.ButtonHTMLAttributes<HTMLButtonElement> & { variant?: ButtonVariant; size?: 'sm' | 'md' }>(
    function Button({ variant = 'primary', size = 'md', className, ...props }, ref) {
        return (
            <button
                ref={ref}
                className={cn(
                    'inline-flex items-center justify-center gap-2 rounded-full font-medium transition disabled:cursor-not-allowed disabled:opacity-50',
                    size === 'sm' ? 'h-8 px-3.5 text-[13px]' : 'h-10 px-5 text-sm',
                    VARIANTS[variant],
                    className,
                )}
                {...props}
            />
        );
    },
);

export function IconButton({ className, label, ...props }: React.ButtonHTMLAttributes<HTMLButtonElement> & { label: string }) {
    return (
        <button
            aria-label={label}
            title={label}
            className={cn(
                'inline-flex size-9 items-center justify-center rounded-full border border-line bg-surface text-fg transition hover:bg-surface-2',
                className,
            )}
            {...props}
        />
    );
}

export const Input = forwardRef<HTMLInputElement, React.InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }>(function Input(
    { className, invalid, ...props },
    ref,
) {
    return (
        <input
            ref={ref}
            className={cn(
                'h-11 w-full rounded-xl border bg-surface px-3.5 text-sm text-fg placeholder:text-faint transition outline-none',
                invalid ? 'border-danger' : 'border-line focus:border-accent',
                className,
            )}
            {...props}
        />
    );
});

export function Field({ label, error, hint, children }: { label: string; error?: string; hint?: React.ReactNode; children: React.ReactNode }) {
    return (
        <label className="block space-y-1.5">
            <span className="text-[13px] font-medium text-fg">{label}</span>
            {children}
            {error ? <span className="block text-[13px] text-danger">{error}</span> : hint ? <span className="block text-[13px] text-muted">{hint}</span> : null}
        </label>
    );
}

export function Card({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('rounded-3xl border border-line bg-surface shadow-soft', className)} {...props} />;
}

export function Badge({ tone = 'neutral', className, ...props }: React.HTMLAttributes<HTMLSpanElement> & { tone?: 'neutral' | 'success' | 'danger' | 'warning' | 'accent' }) {
    const tones = {
        neutral: 'bg-surface-2 text-muted',
        success: 'bg-success/12 text-success',
        danger: 'bg-danger/12 text-danger',
        warning: 'bg-warning/15 text-warning',
        accent: 'bg-accent/12 text-accent',
    };
    return <span className={cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium', tones[tone], className)} {...props} />;
}

export function Flash({ status, error }: { status?: string | null; error?: string | null }) {
    if (!status && !error) return null;
    return (
        <div className={cn('rounded-2xl px-4 py-3 text-sm', error ? 'bg-danger/10 text-danger' : 'bg-success/10 text-success')} role="status">
            {error ?? status}
        </div>
    );
}

export const Textarea = forwardRef<HTMLTextAreaElement, React.TextareaHTMLAttributes<HTMLTextAreaElement> & { invalid?: boolean }>(function Textarea(
    { className, invalid, ...props },
    ref,
) {
    return (
        <textarea
            ref={ref}
            className={cn(
                'w-full rounded-2xl border bg-surface px-3.5 py-3 text-sm leading-relaxed text-fg placeholder:text-faint transition outline-none',
                invalid ? 'border-danger' : 'border-line focus:border-accent',
                className,
            )}
            {...props}
        />
    );
});

export function Select({ className, children, ...props }: React.SelectHTMLAttributes<HTMLSelectElement>) {
    return (
        <select
            className={cn('h-11 w-full rounded-xl border border-line bg-surface px-3 text-sm text-fg outline-none transition focus:border-accent', className)}
            {...props}
        >
            {children}
        </select>
    );
}

export function Segmented<T extends string>({ value, options, onChange, className }: { value: T; options: { value: T; label: string }[]; onChange: (v: T) => void; className?: string }) {
    return (
        <div className={cn('inline-flex rounded-full bg-surface-2 p-1', className)} role="radiogroup">
            {options.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    role="radio"
                    aria-checked={value === o.value}
                    onClick={() => onChange(o.value)}
                    className={cn('rounded-full px-3 py-1 text-[13px] font-medium transition', value === o.value ? 'bg-surface text-fg shadow-soft' : 'text-muted hover:text-fg')}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}
