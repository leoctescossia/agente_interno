import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { AuthLayout } from '@/layouts/AuthLayout';
import { Button, Field, Input } from '@/components/ui';

export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '' });

    return (
        <AuthLayout title="Verificação em duas etapas" subtitle={recovery ? 'Use um dos códigos de recuperação guardados.' : 'Digite o código de 6 dígitos do app autenticador.'}>
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => (recovery ? { recovery_code: d.recovery_code } : { code: d.code }));
                    form.post('/entrar/verificacao');
                }}
            >
                {recovery ? (
                    <Field label="Código de recuperação" error={form.errors.recovery_code}>
                        <Input autoFocus autoComplete="off" value={form.data.recovery_code} onChange={(e) => form.setData('recovery_code', e.target.value)} />
                    </Field>
                ) : (
                    <Field label="Código" error={form.errors.code}>
                        <Input
                            autoFocus
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={6}
                            className="text-center text-lg tracking-[0.5em]"
                            value={form.data.code}
                            onChange={(e) => form.setData('code', e.target.value.replace(/\D/g, ''))}
                        />
                    </Field>
                )}
                <Button type="submit" className="w-full" disabled={form.processing}>
                    Confirmar
                </Button>
                <button type="button" className="w-full text-center text-sm text-muted hover:text-fg" onClick={() => setRecovery(!recovery)}>
                    {recovery ? 'Usar o app autenticador' : 'Usar um código de recuperação'}
                </button>
            </form>
        </AuthLayout>
    );
}
