@props(['shop'])
@php($cart = $shop->cart())
@if ($cart && $cart->items_count)
    <ul class="grow divide-y divide-line overflow-auto px-6">
        @foreach (Laragento\Modules\Carts::make()->items($cart) as $item)
            <li class="flex gap-4 py-5" data-sku="{{ $item['sku'] }}">
                <a href="/{{ $item['url'] }}" class="photo w-20 shrink-0 self-start rounded-xl"><x-picture :url="$item['image']" :widths="[160, 240]" sizes="80px" alt="" width="80" height="100" class="aspect-[4/5] w-full object-contain" loading="lazy" /></a>
                <div class="flex grow flex-col"><div class="flex justify-between gap-3"><a href="/{{ $item['url'] }}" class="font-semibold leading-snug">{{ $item['name'] }}</a><b>{{ $shop->sum($item['own_total'], $cart->quote_currency_code) }}</b></div>
                    @if ($item['choice'])<div class="text-sm text-muted">{{ implode(' / ', $item['choice']) }}</div>@endif
                    <div class="mt-auto flex items-center justify-between pt-2">
                        <div class="flex items-center rounded-full border border-line"><button class="h-8 w-8" x-on:click="set({{ $item['id'] }}, {{ $item['qty'] - 1 }})" aria-label="{{ __('One less') }}">&minus;</button><span class="min-w-6 text-center font-semibold">{{ $item['qty'] }}</span><button class="h-8 w-8" x-on:click="set({{ $item['id'] }}, {{ $item['qty'] + 1 }})" aria-label="{{ __('One more') }}">+</button></div>
                        <button class="text-sm text-muted underline underline-offset-4 hover:text-ink" x-on:click="set({{ $item['id'] }}, 0)" aria-label="{{ __('Remove :name', ['name' => $item['name']]) }}">{{ __('Remove') }}</button></div></div>
            </li>
        @endforeach
    </ul>
    <div class="border-t border-line p-6">
        <p class="mb-1 flex justify-between text-lg font-bold"><span>{{ __('Subtotal') }}</span><span>{{ $shop->sum($cart->subtotal, $cart->quote_currency_code) }}</span></p>
        <p class="mb-4 text-sm text-muted">{{ __('Delivery and taxes are counted at checkout.') }}</p>
        @slots('minicart.bottom')
        <a href="{{ route('checkout') }}" class="button w-full">{{ __('Proceed to Checkout') }}</a>
        <a href="{{ route('cart') }}" class="mt-3 block text-center font-semibold">{{ __('View and Edit Cart') }}</a>
    </div>
@else
    <div class="flex grow flex-col items-center justify-center gap-4 p-6 text-center"><x-icon name="bag" class="h-12 w-12 text-muted" /><p>{{ __('You have no items in your shopping cart.') }}</p></div>
@endif
