@extends('layout')
@inject('shop', 'App\Shop')
@section('title', __('Shopping Cart'))
@section('content')
<h1 class="mb-4 title">{{ __('Shopping Cart') }}</h1>
@if ($paying = session('paying'))
<div class="note mb-4"><p>{{ __('Order :number waits for the payment.', ['number' => $paying]) }}</p><p class="mt-2 flex gap-4"><a class="button" href="{{ route('checkout.pay') }}">{{ __('Pay') }}</a><a class="button-2" href="{{ route('checkout.canceled') }}">{{ __('Cancel the order') }}</a></p></div>
@endif
@if (! $items)<p>{{ __('You have no items in your shopping cart.') }}</p><p class="mt-2"><a href="{{ route('home') }}">{{ __('Continue Shopping') }}</a></p>
@else
<div class="gap-8 lg:flex">
    <form method="post" action="{{ route('cart.update') }}" class="grow">
        @csrf @method('put')
        <table class="w-full"><thead><tr class="border-b border-line text-left"><th class="py-2">{{ __('Item') }}</th><th class="text-right">{{ __('Price') }}</th><th class="px-3 text-center">{{ __('Qty') }}</th><th class="text-right">{{ __('Subtotal') }}</th><th></th></tr></thead>
            @foreach ($items as $item)
                <tr class="border-b border-line align-top" data-sku="{{ $item['sku'] }}"><td class="flex gap-4 py-5"><span class="photo hidden w-24 shrink-0 rounded-xl sm:block"><x-picture :url="$item['image']" :widths="[160, 240]" sizes="100px" alt="" width="100" height="125" class="aspect-[4/5] w-full object-contain" /></span>
                        <div><a href="/{{ $item['url'] }}" class="font-semibold">{{ $item['name'] }}</a>@foreach ($item['choice'] as $label => $value)<div class="text-sm text-muted">{{ $label }}: {{ $value }}</div>@endforeach @slots('cart.item')</div></td>
                    <td class="py-4 text-right">{{ $shop->sum($item['own_price'], $cart->quote_currency_code) }}</td><td class="px-3 py-3 text-center"><input class="field w-16 text-center" type="number" min="0" name="lines[{{ $item['id'] }}]" value="{{ $item['qty'] }}" aria-label="{{ __('Qty') }} {{ $item['name'] }}"></td>
                    <td class="py-4 text-right"><b>{{ $shop->sum($item['own_total'], $cart->quote_currency_code) }}</b></td><td class="py-3 pl-3"><button class="text-xl text-muted" name="lines[{{ $item['id'] }}]" value="0" aria-label="{{ __('Remove :name', ['name' => $item['name']]) }}">&times;</button></td></tr>
            @endforeach</table>
        @slots('cart.items')
        <button class="button-2 float-right mt-4">{{ __('Update Shopping Cart') }}</button>
    </form>
    <aside class="panel mt-8 shrink-0 self-start lg:mt-0 lg:w-96"><h2 class="mb-3 text-2xl font-bold">{{ __('Summary') }}</h2>
        @if ($totals)
        <x-totals :totals="$totals" :is-final="false" />
        @slots('cart.totals')
        <a href="{{ route('checkout') }}" class="button mt-4 w-full py-3 text-base">{{ __('Proceed to Checkout') }}</a>
        <form method="post" action="{{ route('coupon') }}" class="mt-5 border-t border-line pt-4">@csrf @method('put')
            @if ($totals['coupon'])<p>{{ __('Discount Code') }}: <b>{{ $totals['coupon'] }}</b></p><button class="button-2 mt-2" name="remove" value="1">{{ __('Cancel Coupon') }}</button>
            @else<label>{{ __('Apply Discount Code') }}<input class="field mt-1" name="code" value="{{ old('code') }}" placeholder="{{ __('Enter discount code') }}" required></label><button class="button-2 mt-2">{{ __('Apply Discount') }}</button>@endif</form>
        @else<p>{{ $problem }}</p>@endif
        @slots('cart.bottom')
    </aside>
</div>
@endif
@endsection
