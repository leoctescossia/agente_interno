@php /** @var array<string, string> $blocks  rótulo => JSON já formatado */ @endphp
<div style="display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(min(100%,22rem),1fr))">
    @foreach ($blocks as $label => $json)
        <div>
            <div class="text-sm font-medium" style="margin-bottom:.25rem">{{ $label }}</div>
            <pre class="text-xs rounded-lg bg-gray-50 dark:bg-gray-900" style="padding:.75rem;white-space:pre-wrap;word-break:break-word;max-height:60vh;overflow:auto">{{ $json }}</pre>
        </div>
    @endforeach
</div>
