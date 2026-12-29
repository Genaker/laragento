@inject('shop', 'App\Shop')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <x-head :title="__('Checkout')" />
    <x-regions :countries="$countries" />
</head>
<body>
<header class="border-b border-line"><div class="wrap flex items-center justify-between py-5"><x-logo /><a href="{{ route('cart') }}">{{ __('Shopping Cart') }}</a></div></header>
<form method="post" action="{{ route('checkout.place') }}" x-data="checkout(@js(route('checkout.totals')), @js(route('coupon')))" x-on:change="changed($event)" x-on:submit.prevent="place($el)" x-ref="form" class="lg:grid lg:min-h-screen lg:grid-cols-2">
    @csrf
    <main class="space-y-8 px-5 py-8 lg:justify-self-end lg:w-[36rem] lg:pr-12">
        <h1 class="sr-only">{{ __('Checkout') }}</h1>
        <div aria-live="assertive">@foreach ($errors->all() as $error)<p class="note note-bad" role="alert">{{ $error }}</p>@endforeach<p class="note note-bad" x-show="error" x-text="error" style="display:none" role="alert"></p></div>
        <section><div class="mb-3 flex items-baseline justify-between"><h2 class="text-xl font-bold">{{ __('Contact') }}</h2>@if (! $shop->customer())<a href="{{ route('login', ['checkout' => 1]) }}">{{ __('Sign In') }}</a>@endif</div>
            @if ($shop->customer())<p>{{ $shop->customer()->email }}</p>@else<label>{{ __('Email Address') }}<input class="field" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required></label>@endif
            @slots('checkout.contact')</section>
        <section><h2 class="mb-3 text-xl font-bold">{{ $cart->is_virtual ? __('Address') : __('Delivery') }}</h2>
            @if ($addresses)
                <div class="choices mb-3">@foreach ($addresses as $one)<label class="choice"><input type="radio" name="address_id" value="{{ $one['id'] }}" x-model="book" @checked($one['id'] === ($address['id'] ?? null))> <span>{{ $one['firstname'] }} {{ $one['lastname'] }}, {{ str_replace("\n", ', ', $one['street']) }}, {{ $one['city'] }}, {{ $one['region'] }} {{ $one['postcode'] }}, {{ $countries[$one['country_id']]['name'] ?? $one['country_id'] }}</span></label>@endforeach
                    <label class="choice"><input type="radio" name="address_id" value="0" x-model="book"> {{ __('New Address') }}</label></div>
            @endif
            <fieldset x-bind:disabled="book !== '0'" x-show="book === '0'" @if ($addresses) style="display:none" disabled @endif data-book="{{ $address['id'] ?? 0 }}" x-ref="address"><x-address name="address" :address="$addresses ? ['country_id' => $address['country_id']] : $address" :countries="$countries" />
                @if ($shop->customer())<label class="mt-3 block"><input type="checkbox" name="save_address" value="1" checked> {{ __('Save in address book') }}</label>@endif</fieldset></section>
        @if (! $cart->is_virtual)<section><h2 class="mb-3 text-xl font-bold">{{ __('Shipping Methods') }}</h2><div class="choices" x-ref="methods"><x-delivery :totals="$totals" /></div></section>@endif
        @slots('checkout.delivery')
        <section><h2 class="mb-3 text-xl font-bold">{{ __('Payment') }}</h2>
            <div class="choices">@foreach ($payments as $payment)<label class="choice"><input type="radio" name="payment" value="{{ $payment['code'] }}" x-model="payment" @checked($loop->first) required> {{ __($payment['title']) }}</label>@if ($payment['text'])<p class="whitespace-pre-line border-t border-line bg-soft p-4" x-show="payment === @js($payment['code'])">{{ __($payment['text']) }}</p>@endif
                @if (! empty($payment['fields']))<fieldset class="grid gap-3 border-t border-line bg-soft p-4 sm:grid-cols-2" x-show="payment === @js($payment['code'])" x-bind:disabled="payment !== @js($payment['code'])">
                    @foreach ($payment['fields'] as $name => $field)<label>{{ __($field['label']) }}
                        @isset($field['options'])<select class="field" name="details[{{ $name }}]">@foreach ($field['options'] as $value => $label)<option value="{{ $value }}">{{ __($label) }}</option>@endforeach</select>
                        @else<input class="field" name="details[{{ $name }}]" autocomplete="{{ $field['autocomplete'] ?? 'off' }}" @if ($field['numeric'] ?? false) inputmode="numeric" @endif required>@endisset</label>@endforeach</fieldset>@endif @endforeach
                @if ($isDemo)
                <label class="choice"><input type="radio" name="payment" value="card" x-model="payment"> {{ __('Credit card') }} <span class="ml-auto rounded bg-line px-2 text-xs">{{ __('demo') }}</span></label>
                {{-- these fields have no names: the browser never sends them --}}
                <div class="grid grid-cols-2 gap-3 border-t border-line bg-soft p-4" x-show="payment === 'card'" style="display:none"><p class="col-span-2 text-xs">{{ __('This is a demonstration. Do not type a real card: nothing is sent or charged, and the answer is always "declined".') }}</p>
                    <input class="field col-span-2" placeholder="{{ __('Card number') }}" aria-label="{{ __('Card number') }}" autocomplete="off" inputmode="numeric"><input class="field" placeholder="{{ __('MM / YY') }}" aria-label="{{ __('MM / YY') }}" autocomplete="off"><input class="field" placeholder="CVV" aria-label="CVV" autocomplete="off"></div>
                @endif</div></section>
        @slots('checkout.payment')
        <section><h2 class="mb-3 text-xl font-bold">{{ __('Billing address') }}</h2>
            <div class="choices"><label class="choice"><input type="radio" name="same" value="1" x-model="same" checked> {{ $cart->is_virtual ? __('The same address') : __('Same as shipping address') }}</label><label class="choice"><input type="radio" name="same" value="0" x-model="same"> {{ __('Use a different billing address') }}</label></div>
            <fieldset class="mt-3" x-show="same === '0'" x-bind:disabled="same !== '0'" style="display:none" disabled><x-address name="billing" :address="['country_id' => $address['country_id']]" :countries="$countries" /></fieldset></section>
        {{-- the same form sent twice makes one order --}}
        <input type="hidden" name="key" value="{{ $key }}">
        <input type="hidden" name="total" value="{{ $totals['total'] }}" x-ref="total">
        @if ($agreements)<section class="space-y-3">@foreach ($agreements as $one)
            <div>@if ($one['is_required'])<label class="flex gap-2"><input type="checkbox" name="agreements[]" value="{{ $one['id'] }}" required> <span>{{ $one['label'] }}</span></label>@endif
                <details class="fold"><summary>{{ $one['name'] }}</summary><div class="prose max-h-60 overflow-auto pb-4 text-sm">{!! $one['html'] !!}</div></details></div>@endforeach</section>@endif
        <x-captcha form="checkout" />
        @slots('checkout.button')
        <button class="button h-14 w-full text-base" x-bind:disabled="isBusy">{{ __('Place Order') }}</button>
    </main>
    <aside class="border-l border-line bg-soft px-5 py-8 lg:pl-12"><div class="lg:sticky lg:top-8 lg:max-w-md" x-ref="summary"><x-summary :items="$items" :totals="$totals" /></div></aside>
</form>
</body>
</html>
