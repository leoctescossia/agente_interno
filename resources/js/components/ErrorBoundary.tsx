import { Component, type ReactNode } from 'react';
import { Button } from '@/components/ui';

/** Um erro no conteúdo da página mostra este aviso, com o menu no lugar, em vez de apagar a tela inteira. */
export class ErrorBoundary extends Component<{ url: string; children: ReactNode }, { failed: boolean }> {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidUpdate(prev: { url: string }) {
        if (this.state.failed && prev.url !== this.props.url) this.setState({ failed: false });
    }

    render() {
        if (!this.state.failed) return this.props.children;
        return (
            <div role="alert" className="flex h-full flex-col items-center justify-center gap-3 px-6 text-center">
                <h2 className="text-lg font-semibold">Esta tela teve um erro</h2>
                <p className="max-w-md text-sm text-muted">O que já foi salvo continua guardado. Recarregue para continuar; se o erro voltar, use o menu para abrir outra tela.</p>
                <Button onClick={() => window.location.reload()}>Recarregar a tela</Button>
            </div>
        );
    }
}
