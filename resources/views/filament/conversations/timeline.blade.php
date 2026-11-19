@php /** @var list<array<string, mixed>> $items */ @endphp
<div class="ane-timeline" style="display:flex;flex-direction:column;gap:.5rem;max-height:70vh;overflow-y:auto;">
    @forelse ($items as $item)
        @php $out = $item['direction'] === 'out'; @endphp
        <div style="display:flex;justify-content:{{ $out ? 'flex-end' : 'flex-start' }}">
            <div @class([
                    'rounded-lg px-3 py-2 text-sm',
                    'bg-primary-50 dark:bg-primary-950' => $out,
                    'bg-gray-100 dark:bg-gray-800' => ! $out,
                ]) style="max-width:85%">
                <div class="text-xs text-gray-500 dark:text-gray-400" style="margin-bottom:.25rem">
                    {{ $out ? 'Ane' : $item['role'] }}
                    @if ($item['seq']) · #{{ $item['seq'] }} @endif
                    · {{ $item['at'] }}
                    @if ($item['status']) · {{ $item['status'] }} @endif
                    @if ($item['shadow']) · sombra @endif
                </div>
                @if ($item['text'] !== '')
                    <div style="white-space:pre-wrap;word-break:break-word">{{ $item['text'] }}</div>
                @endif
                @foreach ($item['attachments'] as $attachment)
                    <div class="text-xs" style="margin-top:.25rem">
                        📎 {{ $attachment['kind'] }} ({{ $attachment['mime'] ?? '?' }}) · {{ $attachment['status'] }}
                        @if ($attachment['problem']) · <span class="text-danger-600">{{ $attachment['problem'] }}</span> @endif
                        @if ($attachment['previewUrl'])
                            · <a href="{{ $attachment['previewUrl'] }}" target="_blank" rel="noopener noreferrer" class="text-primary-600 underline">ver arquivo</a>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @empty
        <p class="text-sm text-gray-500">Sem mensagens.</p>
    @endforelse
</div>
