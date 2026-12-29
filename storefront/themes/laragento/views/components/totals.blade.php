@props(['totals', 'isFinal' => true])
@inject('shop', 'App\Shop')
@php($sums = $totals['currency'])
@php($isInside = $totals['is_tax_inside'] ? '_with_tax' : '')
@php($sum = fn ($name, $sign = 1) => $shop->sum($sign * $sums[$name], $sums['code']))
<table class="w-full [&_td]:py-1 [&_td:last-child]:text-right" data-totals>
    <tr><td>{{ __('Subtotal') }}</td><td data-total="subtotal">{{ $sum("subtotal{$isInside}") }}</td></tr>
    @if ($totals['discount'] > 0)<tr><td>{{ __('Discount') }}@if ($totals['discount_labels']) <span class="text-xs text-muted">({{ implode(', ', $totals['discount_labels']) }})</span>@endif</td><td data-total="discount">{{ $sum('discount', -1) }}</td></tr>@endif
    @if ($totals['method'])<tr><td>{{ __('Shipping') }} <span class="text-xs text-muted">({{ array_column($totals['methods'], 'title', 'code')[$totals['method']] }})</span></td><td data-total="shipping">{{ $sum("shipping{$isInside}") }}</td></tr>@endif
    @if ($totals['tax'] > 0 && ! $isInside)<tr><td>{{ __('Tax') }}</td><td data-total="tax">{{ $sum('tax') }}</td></tr>@endif
    @foreach ($totals['credits'] ?? [] as $credit)<tr><td>{{ $credit['label'] }}</td><td data-total="credit">{{ $shop->sum(-$credit['own'], $sums['code']) }}</td></tr>@endforeach
    <tr class="border-t border-line text-lg font-semibold"><td>{{ $isFinal ? __('Total') : __('Order Total') }}</td><td data-total="total">{{ $sum('total') }}</td></tr>
    @if ($totals['tax'] > 0 && $isInside)<tr class="text-sm text-muted"><td>{{ __('Including tax') }}</td><td data-total="tax">{{ $sum('tax') }}</td></tr>@endif
</table>
