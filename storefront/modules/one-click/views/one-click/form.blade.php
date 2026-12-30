@extends('layout')
@section('title', __('Order in one click'))
@section('content')
<h1 class="mb-6 title">{{ __('Order in one click') }}</h1>
<div class="grid items-start gap-8 md:grid-cols-2">
    <form method="post" action="{{ route('one-click.place') }}" class="space-y-4">@csrf<input type="hidden" name="key" value="{{ Str::random(40) }}">
        <p>{{ __('Leave your contact, and we call you back.') }} {{ __('We agree on the delivery and the payment by phone.') }}</p>
        @isset($fields['name'])<label class="block">{{ __('Your name') }}<input class="field" id="one-click-name" name="name" value="{{ old('name', trim($customer?->firstname.' '.$customer?->lastname)) }}" maxlength="255" autocomplete="name" required></label>@endisset
        @isset($fields['phone'])<label class="block">{{ __('Phone') }}<input class="field" id="one-click-phone" name="phone" type="tel" value="{{ old('phone') }}" maxlength="25" autocomplete="tel" placeholder="+380 50 123 45 67" @required($fields['phone'])></label>@endisset
        @isset($fields['email'])<label class="block">{{ __('Email') }}<input class="field" id="one-click-email" name="email" type="email" value="{{ old('email', $customer?->email) }}" maxlength="255" autocomplete="email" @required($fields['email'])></label>@endisset
        @isset($fields['comment'])<label class="block">{{ __('Comment') }}<textarea class="field" id="one-click-comment" name="comment" rows="2" maxlength="1000" placeholder="{{ __('When is it better to call you?') }}">{{ old('comment') }}</textarea></label>@endisset
        <x-captcha form="checkout" />
        <button class="button w-full">{{ __('Order, call me back') }}</button>
    </form>
    <aside class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Your order') }}</h2>
        @foreach ($items as $item)<div class="flex justify-between gap-4 border-b border-line py-2"><span>{{ $item['name'] }} × {{ $item['qty'] + 0 }}</span><b>{{ $shop->sum($item['own_total'], $totals['currency']['code']) }}</b></div>@endforeach
        <p class="mt-3 flex justify-between text-lg"><span>{{ __('Total') }}</span><b>{{ $shop->sum($totals['currency']['total'], $totals['currency']['code']) }}</b></p>
        <p class="mt-3"><a class="link" href="{{ route('cart') }}">{{ __('Change the cart') }}</a></p>
    </aside>
</div>
@endsection
