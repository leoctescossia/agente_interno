<?php

namespace App\Http\Controllers\App;

use App\Domain\Panel\Simulator;
use App\Http\Controllers\App\Concerns\PanelContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Simulador (fase F): conversa de teste pelo MESMO pipeline da API (ingestão → fila → turno →
 * agentes). A conversa atual fica na sessão; as respostas aparecem ao vivo pelas execuções.
 */
final class SimulatorController
{
    use PanelContext;

    public function show(Request $request, Simulator $simulator): Response
    {
        $this->ensureOperator($request);

        return Inertia::render('Simulator/Index', [
            ...$simulator->state($this->currentKey($request)),
            'tenantId' => $this->tenant()->id,
            'maxUploadKb' => (int) ceil((int) config('ane.media.max_upload_bytes') / 1024),
        ]);
    }

    public function send(Request $request, Simulator $simulator): RedirectResponse
    {
        $this->ensureOperator($request);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:'.(int) config('ane.messages.max_text_chars')],
            'file' => ['nullable', 'file', 'max:'.(int) ceil((int) config('ane.media.max_upload_bytes') / 1024)],
        ]);
        $file = $request->file('file');
        if (blank($data['text'] ?? null) && $file === null) {
            throw ValidationException::withMessages(['text' => 'Escreva uma mensagem ou anexe um arquivo.']);
        }
        $simulator->send($this->currentKey($request), $data['text'] ?? null, $file instanceof UploadedFile ? $file : null, $this->user($request));

        return back();
    }

    public function reset(Request $request): RedirectResponse
    {
        $this->ensureOperator($request);
        $request->session()->put($this->sessionKey(), Simulator::newConversationKey());

        return back();
    }

    private function currentKey(Request $request): string
    {
        $key = $request->session()->get($this->sessionKey());
        if (! is_string($key)) {
            $key = Simulator::newConversationKey();
            $request->session()->put($this->sessionKey(), $key);
        }

        return $key;
    }

    private function sessionKey(): string
    {
        return 'simulator.'.$this->tenant()->id;
    }
}
