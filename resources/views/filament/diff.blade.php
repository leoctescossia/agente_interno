@php /** @var string $diff */ @endphp
<pre class="text-xs rounded-lg bg-gray-50 dark:bg-gray-900" style="padding:.75rem;max-height:70vh;overflow:auto">@foreach (explode("\n", $diff) as $line)<span @class([
    'text-success-700 dark:text-success-400' => str_starts_with($line, '+'),
    'text-danger-700 dark:text-danger-400' => str_starts_with($line, '-'),
    'text-gray-400' => $line === '@@',
])>{{ $line }}</span>
@endforeach</pre>
