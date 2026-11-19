<x-filament-panels::page>
    <div @if ($waiting) wire:poll.2s @else wire:poll.10s @endif style="display:flex;flex-direction:column;gap:1rem">
        <x-filament::section>
            <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:space-between">
                <div class="text-sm">
                    <span class="font-medium">Conversa:</span> <code>{{ $conversationKey }}</code>
                    @if ($etapa) · <span class="font-medium">etapa:</span> {{ $etapa }} @endif
                    @if ($conversation) · <span class="font-medium">status:</span> {{ $conversation->status->value }} @endif
                    @if ($lastTurn) · <span class="font-medium">último turno:</span> {{ $lastTurn->status->value }}@if ($lastTurn->error) <span class="text-danger-600">(erro)</span>@endif @endif
                </div>
                <div style="display:flex;gap:.5rem">
                    @if ($detailUrl)
                        <x-filament::button tag="a" :href="$detailUrl" color="gray" size="sm" icon="heroicon-o-magnifying-glass">Detalhe</x-filament::button>
                    @endif
                    <x-filament::button wire:click="newConversation" color="gray" size="sm" icon="heroicon-o-plus">Nova conversa</x-filament::button>
                </div>
            </div>
            <p class="text-xs text-gray-500" style="margin-top:.5rem">
                Mesmo pipeline da API (debounce, fila, LLM, validador). Precisa do Horizon rodando. As chamadas ao modelo são reais e têm custo.
            </p>
        </x-filament::section>

        <x-filament::section>
            <div style="display:flex;flex-direction:column;gap:.5rem;min-height:12rem;max-height:60vh;overflow-y:auto">
                @forelse ($messages as $message)
                    @php $out = $message->direction === 'out'; @endphp
                    <div style="display:flex;justify-content:{{ $out ? 'flex-start' : 'flex-end' }}">
                        <div @class(['rounded-lg px-3 py-2 text-sm', 'bg-gray-100 dark:bg-gray-800' => $out, 'bg-primary-50 dark:bg-primary-950' => ! $out]) style="max-width:80%">
                            <div class="text-xs text-gray-500">{{ $out ? 'Ane' : 'você' }} · {{ $message->created_at->format('H:i:s') }}
                                @if (! $out && $message->status) · {{ $message->status->value }} @endif</div>
                            @if ($message->content)<div style="white-space:pre-wrap;word-break:break-word">{{ $message->content }}</div>@endif
                            @foreach ($message->attachments as $attachment)
                                <div class="text-xs">📎 {{ $attachment->filename ?? $attachment->kind }} · {{ $attachment->status }}@if ($attachment->problem) · {{ $attachment->problem }}@endif</div>
                            @endforeach
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Mande a primeira mensagem.</p>
                @endforelse
                @if ($waiting)
                    <p class="text-xs text-gray-500">Processando…</p>
                @endif
            </div>
        </x-filament::section>

        <form wire:submit="send" style="display:flex;flex-direction:column;gap:.5rem">
            <textarea wire:model="text" rows="2" placeholder="Mensagem do cliente…"
                class="fi-input block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-white/5"></textarea>
            @error('text') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
            <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;justify-content:space-between">
                <input type="file" wire:model="upload" accept="image/*,application/pdf" class="text-sm">
                @error('upload') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                <x-filament::button type="submit" icon="heroicon-o-paper-airplane" wire:loading.attr="disabled">Enviar</x-filament::button>
            </div>
        </form>
    </div>
</x-filament-panels::page>
