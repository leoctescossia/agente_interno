import { Link, useForm, usePage } from '@inertiajs/react';
import { QRCodeSVG } from 'qrcode.react';
import { AuthLayout } from '@/layouts/AuthLayout';
import { Button, Field, Flash, Input } from '@/components/ui';

interface Props {
    enabled: boolean;
    required: boolean;
    secret: string | null;
    otpauthUrl: string | null;
    remainingRecoveryCodes: number;
    recoveryCodes: string[] | null;
}

export default function TwoFactorSetup({ enabled, required, secret, otpauthUrl, remainingRecoveryCodes, recoveryCodes }: Props) {
    const { flash } = usePage().props;
    const form = useForm({ code: '' });
    const submit = (url: string) => (e: React.FormEvent) => {
        e.preventDefault();
        form.post(url, { onSuccess: () => form.reset() });
    };

    return (
        <AuthLayout
            title="Autenticação em duas etapas"
            subtitle={enabled ? 'Ativa. Use o app autenticador ao entrar.' : required ? 'Obrigatória: configure o app autenticador para continuar.' : 'Proteja sua conta com um app autenticador.'}
        >
            <div className="space-y-5">
                <Flash status={flash.status} />

                {recoveryCodes ? (
                    <div className="space-y-2">
                        <p className="text-sm font-medium">Guarde estes códigos de recuperação. Eles não serão mostrados de novo.</p>
                        <ul className="grid grid-cols-1 gap-1 rounded-2xl bg-surface-2 p-3 font-mono text-[13px]">
                            {recoveryCodes.map((c) => (
                                <li key={c}>{c}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {!enabled && otpauthUrl && secret ? (
                    <form className="space-y-4" onSubmit={submit('/seguranca/2fa')}>
                        <div className="flex justify-center rounded-2xl bg-white p-4">
                            <QRCodeSVG value={otpauthUrl} size={168} />
                        </div>
                        <p className="text-center text-xs break-all text-muted">
                            Ou digite a chave: <span className="font-mono text-fg">{secret}</span>
                        </p>
                        <Field label="Código do app" error={form.errors.code}>
                            <Input inputMode="numeric" maxLength={6} className="text-center tracking-[0.4em]" value={form.data.code} onChange={(e) => form.setData('code', e.target.value.replace(/\D/g, ''))} />
                        </Field>
                        <Button type="submit" className="w-full" disabled={form.processing}>
                            Ativar
                        </Button>
                    </form>
                ) : null}

                {enabled ? (
                    <form className="space-y-3" onSubmit={submit('/seguranca/2fa/codigos')}>
                        <p className="text-sm text-muted">Códigos de recuperação restantes: {remainingRecoveryCodes}</p>
                        <Field label="Código do app para gerar novos códigos" error={form.errors.code}>
                            <Input inputMode="numeric" maxLength={6} value={form.data.code} onChange={(e) => form.setData('code', e.target.value.replace(/\D/g, ''))} />
                        </Field>
                        <Button type="submit" variant="secondary" className="w-full" disabled={form.processing}>
                            Gerar novos códigos
                        </Button>
                        <Link href="/painel" className="block text-center text-sm text-muted hover:text-fg">
                            Ir para o painel
                        </Link>
                    </form>
                ) : null}
            </div>
        </AuthLayout>
    );
}
