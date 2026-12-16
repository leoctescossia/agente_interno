import { router } from '@inertiajs/react';
import { AuthLayout } from '@/layouts/AuthLayout';
import { Button } from '@/components/ui';

export default function NoTenant() {
    return (
        <AuthLayout title="Nenhuma empresa" subtitle="Sua conta ainda não tem acesso a nenhuma empresa. Peça acesso a um administrador.">
            <Button variant="secondary" className="w-full" onClick={() => router.post('/sair')}>
                Sair
            </Button>
        </AuthLayout>
    );
}
