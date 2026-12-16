import * as RDialog from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { cn } from '@/lib/cn';

export function Dialog({
    open,
    onOpenChange,
    title,
    description,
    children,
    className,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: string;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <RDialog.Root open={open} onOpenChange={onOpenChange}>
            <RDialog.Portal>
                <RDialog.Overlay className="fixed inset-0 z-40 bg-black/30 backdrop-blur-[2px]" />
                <RDialog.Content
                    className={cn(
                        'fixed top-1/2 left-1/2 z-50 max-h-[88vh] w-[calc(100vw-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-3xl border border-line bg-surface p-6 shadow-soft outline-none',
                        className,
                    )}
                >
                    <div className="mb-5 flex items-start justify-between gap-4">
                        <div>
                            <RDialog.Title className="text-lg font-semibold">{title}</RDialog.Title>
                            {description ? <RDialog.Description className="mt-1 text-sm text-muted">{description}</RDialog.Description> : null}
                        </div>
                        <RDialog.Close className="rounded-full p-1.5 text-muted hover:bg-surface-2 hover:text-fg" aria-label="Fechar">
                            <X className="size-4" />
                        </RDialog.Close>
                    </div>
                    {children}
                </RDialog.Content>
            </RDialog.Portal>
        </RDialog.Root>
    );
}
