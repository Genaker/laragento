@props(['product'])
@if ($product['price'] !== null)
    <div class="price">@if ($product['type'] === 'configurable' && $product['is_from'])<span class="text-sm font-normal text-muted">{{ __('As low as') }}</span> @elseif ($product['type'] === 'grouped')<span class="text-sm font-normal text-muted">{{ __('Starting at') }}</span> @endif<b @class(['text-accent' => $product['old_price']])>@money($product['price'])</b>
        @if ($product['old_price'])<s class="ml-1.5 text-sm font-normal text-muted">@money($product['old_price'])</s>@endif</div>
@endif
