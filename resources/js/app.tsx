import '../css/app.css';
import { createInertiaApp } from '@inertiajs/react';
import { setupEcho } from '@/lib/echo';

setupEcho();

createInertiaApp({
    title: (title) => (title ? `${title} · Ane` : 'Ane'),
    // Cada página vira um pedaço separado do bundle (o canvas de fluxos é grande).
    resolve: (name) => {
        const pages = import.meta.glob('./pages/**/*.tsx');
        const page = pages[`./pages/${name}.tsx`];
        if (!page) throw new Error(`Página não encontrada: ${name}`);
        return page() as never;
    },
    progress: { color: 'var(--accent)' },
});
