<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Memory\StateRepository;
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

    public function show(Request $request, StateRepository $states): Response
    {
        $this->ensureOperator($request);
        $key = $this->currentKey($request);
        $conversation = Conversation::query()->where('conversation_key', $key)->first();
        $messages = $conversation === null ? collect() : Message::query()->where('conversation_id', $conversation->id)
            ->with('attachments')->orderBy('created_at')->orderBy('seq')->orderBy('part')->get();
        $lastTurn = $conversation === null ? null : Turn::query()->where('conversation_id', $conversation->id)
            ->where('dry_run', false)->orderByDesc('created_at')->first();
        $state = $conversation !== null ? $states->load($conversation) : null;
        $execution = $conversation !== null ? Execution::query()->where('conversation_id', $conversation->id)->where('dry_run', false)->orderByDesc('started_at')->first() : null;

        return Inertia::render('Simulator/Index', [
            'conversationKey' => $key,
            'conversationId' => $conversation?->id,
            'messages' => $messages->map(fn (Message $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'text' => (string) $m->content,
                'status' => $m->status?->value,
                'at' => $m->created_at->toIso8601String(),
                'attachments' => $m->attachments->map(fn (MessageAttachment $a) => ['id' => $a->id, 'kind' => $a->kind, 'status' => $a->status, 'problem' => $a->problem])->values(),
            ])->values(),
            'etapa' => $state?->etapa(),
            'agent' => $state !== null ? ($state->core['agente_responsavel'] ?? null) : null,
            'waiting' => $lastTurn !== null && ! $lastTurn->status->isFinal(),
            'lastError' => $lastTurn?->error,
            'executionId' => $execution?->id,
            'executionStatus' => $execution?->status,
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
