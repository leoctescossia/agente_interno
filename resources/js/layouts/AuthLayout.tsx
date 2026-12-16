import { Head } from '@inertiajs/react';
import { AgentAvatar } from '@/components/AgentAvatar';
import { ThemeToggle } from '@/components/ThemeToggle';
import { Card } from '@/components/ui';

export function AuthLayout({ title, subtitle, children }: { title: string; subtitle?: string; children: React.ReactNode }) {
    return (
        <div className="flex min-h-full flex-col items-center justify-center px-4 py-10">
            <Head title={title} />
            <div className="absolute top-4 right-4">
                <ThemeToggle />
            </div>
            <div className="mb-8 flex items-end gap-2" aria-hidden>
                <AgentAvatar shape="gota" color="#4fbfa8" size={44} />
                <AgentAvatar shape="quadrado" color="#8b5cf6" size={52} />
                <AgentAvatar shape="flor" color="#ec4899" size={44} />
            </div>
            <Card className="w-full max-w-sm p-7">
                <h1 className="text-xl font-semibold tracking-tight">{title}</h1>
                {subtitle ? <p className="mt-1 text-sm text-muted">{subtitle}</p> : null}
                <div className="mt-6">{children}</div>
            </Card>
        </div>
    );
}
