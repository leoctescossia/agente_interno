@php /** @var list<array<string, mixed>> $rows */ @endphp
<div style="display:flex;flex-direction:column;gap:1rem">
    <div style="overflow-x:auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-gray-500 dark:text-gray-400">
                    <th class="py-1 pe-3">Campo</th><th class="py-1 pe-3">Valor</th><th class="py-1 pe-3">Fonte</th>
                    <th class="py-1 pe-3">Confiança</th><th class="py-1">Confirmado em</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-1 pe-3 font-medium">{{ $row['campo'] }} @if ($row['pii']) <span class="text-xs text-gray-400">pii</span> @endif</td>
                        <td class="py-1 pe-3" style="word-break:break-word">{{ $row['valor'] }}</td>
                        <td class="py-1 pe-3">{{ $row['fonte'] }}</td>
                        <td class="py-1 pe-3">{{ $row['confianca'] !== null ? number_format((float) $row['confianca'], 2, ',', '') : '—' }}</td>
                        <td class="py-1">{{ $row['confirmado_em'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-2 text-gray-500">Nenhum dado coletado.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <details>
        <summary class="cursor-pointer text-sm text-gray-600 dark:text-gray-300">Campos do núcleo (etapa, tentativas, última pergunta…)</summary>
        @if ($hasDocuments)
            <p class="text-xs text-gray-500" style="margin-top:.25rem">Registro de documentos oculto: revele os dados pessoais para ver.</p>
        @endif
        <pre class="text-xs" style="white-space:pre-wrap;margin-top:.5rem">{{ $core }}</pre>
    </details>
</div>
