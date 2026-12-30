{{-- in the summary of the checkout: a gift card, the store credit and the points --}}
@inject('balances', 'App\Enterprise\Balances')
@php($cart = app(App\Shop::class)->cart())
@php($used = $cart ? array_column(app(App\Enterprise\Credits::class)->inCart($cart), null, 'id') : [])
@if ($cart)<div class="mt-5 space-y-3 border-t border-line pt-4">
    @if ($balances->isOn('gift-cards'))
        @foreach ($used as $one)@if ($one->kind === 'gift-cards')<span class="chip bg-line">{{ App\Enterprise\Credits::label($one) }} <button type="button" x-on:click="credit({remove: {{ $one->id }}})" aria-label="{{ __('Remove') }}">&times;</button></span>@endif @endforeach
        <div class="flex gap-2"><input class="field" x-ref="card" placeholder="{{ __('Gift card') }}" aria-label="{{ __('Gift card') }}" autocomplete="off" x-on:keydown.enter.prevent="credit({code: $refs.card.value})"><button type="button" class="button-2" x-on:click="credit({code: $refs.card.value})">{{ __('Apply') }}</button></div>
    @endif
    @foreach ($cart->customer_id ? ['store-credit', 'points'] : [] as $kind)@if ($balances->isOn($kind))
        @php($own = $balances->peek($kind, (int) $cart->customer_id))
        @if ($own && $balances->isUsable($own) && $balances->worth($own) > 0)<label class="flex items-center gap-2"><input type="checkbox" x-on:change.stop="credit({kind: @js($kind), use: $el.checked ? 1 : 0})" @checked(isset($used[$own->id]))>
            <span>{{ $kind === 'points' ? __('Use :points points (:sum)', ['points' => $own->amount, 'sum' => App\Enterprise\Credits::money($balances->worth($own))]) : __('Use store credit (:sum)', ['sum' => App\Enterprise\Credits::money($own->amount)]) }}</span></label>@endif
    @endif @endforeach</div>@endif
