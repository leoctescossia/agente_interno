import { useForm } from '@inertiajs/react';
import { AuthLayout } from '@/layouts/AuthLayout';
import { Button, Field, Input } from '@/components/ui';

export default function Login() {
    const form = useForm({ email: '', password: '', remember: false });

    return (
        <AuthLayout title="Entrar" subtitle="Plataforma de agentes de IA">
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/entrar', { onFinish: () => form.reset('password') });
                }}
            >
                <Field label="E-mail" error={form.errors.email}>
                    <Input type="email" autoComplete="username" autoFocus value={form.data.email} invalid={!!form.errors.email} onChange={(e) => form.setData('email', e.target.value)} />
                </Field>
                <Field label="Senha" error={form.errors.password}>
                    <Input type="password" autoComplete="current-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                </Field>
                <label className="flex items-center gap-2 text-sm text-muted">
                    <input type="checkbox" className="size-4 rounded accent-[var(--accent)]" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                    Manter conectado
                </label>
                <Button type="submit" className="w-full" disabled={form.processing}>
                    Entrar
                </Button>
            </form>
        </AuthLayout>
    );
}
