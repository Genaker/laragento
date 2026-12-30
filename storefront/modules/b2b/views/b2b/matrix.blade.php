{{-- in the slot product.buttons --}}
@if ($product['type'] === 'configurable' && $product['in_stock'] && ! $options && ! empty($choice['variants']))
@php($matrix = app(Laragento\B2B\Matrix::class)->of($choice))
<details class="fold mt-4 border-t border-line" data-matrix><summary>{{ __('Order several at once') }}</summary>
    <form method="post" action="{{ route('matrix.add') }}" class="pb-5">@csrf
        <div class="overflow-x-auto"><table class="w-full text-sm"><tr class="text-left"><th></th>@foreach ($matrix['columns'] as $label)<th class="px-1 py-2 text-center">{{ $label }}</th>@endforeach</tr>
            @foreach ($matrix['rows'] as $row)<tr class="border-t border-line"><th class="py-2 pr-3 text-left font-semibold">{{ $row['label'] }}</th>
                @foreach ($matrix['columns'] as $column => $label)<td class="px-1 py-2 text-center">@if (($one = $row['cells'][$column] ?? null) && $one['in_stock'])<input class="field w-16 px-1 text-center" type="number" min="0" inputmode="numeric" name="qty[{{ $one['id'] }}]" aria-label="{{ $row['label'] }} {{ $label }}"><div class="mt-1 text-xs text-muted">{{ $one['price'] }}</div>@else<span class="text-muted" title="{{ __('Out of stock') }}">—</span>@endif</td>@endforeach</tr>@endforeach</table></div>
        <button class="button mt-3 w-full">{{ __('Add all to the cart') }}</button></form></details>@endif
