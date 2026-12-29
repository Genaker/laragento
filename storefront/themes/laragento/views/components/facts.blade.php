@props(['facts'])
{{-- Label => value; the ones without a value are not shown --}}
<dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">@foreach (array_filter($facts, fn ($value) => $value !== null && $value !== '') as $label => $value)<dt class="text-muted">{{ $label }}</dt><dd class="min-w-0 break-words">{{ $value }}</dd>@endforeach{{ $slot }}</dl>
