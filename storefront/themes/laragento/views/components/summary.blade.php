@props(['items', 'totals'])
@inject('shop', 'App\Shop')
<ul>@foreach ($items as $item)
    <li class="flex items-center gap-4 py-2"><span class="relative shrink-0"><x-picture :url="$item['image']" :widths="[80, 160]" sizes="64px" alt="" width="64" height="64" class="h-16 w-16 rounded-xl border border-line bg-white object-contain" /><span class="badge absolute -right-2 -top-2 !bg-ink">{{ $item['qty'] }}</span></span>
        <span class="grow">{{ $item['name'] }}@if ($item['choice'])<br><span class="text-xs text-muted">{{ implode(' / ', $item['choice']) }}</span>@endif</span><span>{{ $shop->sum($item['own_total'], $totals['currency']['code']) }}</span></li>@endforeach</ul>
<div class="my-4 flex gap-2">
    @if ($totals['coupon'])<span class="chip bg-line">{{ $totals['coupon'] }} <button type="button" x-on:click="coupon('')" aria-label="{{ __('Cancel Coupon') }}">&times;</button></span>
    @else<input class="field" x-ref="code" placeholder="{{ __('Discount code') }}" aria-label="{{ __('Discount code') }}" x-on:keydown.enter.prevent="coupon($refs.code.value)"><button type="button" class="button-2" x-on:click="coupon($refs.code.value)">{{ __('Apply') }}</button>@endif
</div>
<x-totals :totals="$totals" />
@slots('checkout.summary')
