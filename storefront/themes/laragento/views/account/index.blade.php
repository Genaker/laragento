@extends('account.frame')
@section('title', __('My Account'))
@section('account')
<div class="grid gap-8 md:grid-cols-2"><div><h2 class="mb-2 border-b border-line pb-2 text-lg font-semibold">{{ __('Contact Information') }}</h2><p>{{ $customer->firstname }} {{ $customer->lastname }}<br>{{ $customer->email }}</p></div>
    <div><h2 class="mb-2 border-b border-line pb-2 text-lg font-semibold">{{ __('Default Shipping Address') }}</h2>@if ($address = collect($addresses)->firstWhere('is_shipping'))<x-lines :address="$address" />@else<p>{{ __('You have not set a default shipping address.') }} <a href="{{ route('addresses') }}">{{ __('Add New Address') }}</a></p>@endif</div></div>
<h2 class="mb-2 mt-8 text-lg font-semibold">{{ __('Recent Orders') }}</h2><x-orders :orders="$orders" />
<h2 class="mb-2 mt-8 text-lg font-semibold">{{ __('Newsletter') }}</h2>
<form method="post" action="{{ route('newsletter') }}" class="flex flex-wrap items-center gap-4">@csrf<span>{{ $isSubscribed ? __('You are subscribed to our newsletter.') : __("You aren't subscribed to our newsletter.") }}</span>
    @if ($isSubscribed)<input type="hidden" name="off" value="1">@endif<button class="button-2">{{ $isSubscribed ? __('Unsubscribe') : __('Subscribe') }}</button></form>
<details class="mt-8"><summary class="cursor-pointer link">{{ __('Edit Account Information') }}</summary><form method="post" action="{{ route('profile') }}" class="mt-3 max-w-md space-y-3">@csrf @method('put')
    <label class="block">{{ __('First Name') }}<input class="field" name="firstname" value="{{ $customer->firstname }}" autocomplete="given-name" required></label><label class="block">{{ __('Last Name') }}<input class="field" name="lastname" value="{{ $customer->lastname }}" autocomplete="family-name" required></label><label class="block">{{ __('Email') }}<input class="field" type="email" name="email" value="{{ $customer->email }}" autocomplete="email" required></label>
    <label class="block">{{ __('Current Password') }} <span class="text-sm text-muted">{{ __('only for a new email') }}</span><input class="field" type="password" name="current_password" autocomplete="current-password"></label><button class="button">{{ __('Save') }}</button></form></details>
<details class="mt-4"><summary class="cursor-pointer link">{{ __('Change Password') }}</summary><form method="post" action="{{ route('password') }}" class="mt-3 max-w-md space-y-3">@csrf @method('put')
    <label class="block">{{ __('Current Password') }}<input class="field" type="password" name="current_password" autocomplete="current-password" required></label><label class="block">{{ __('New Password') }}<input class="field" type="password" name="password" autocomplete="new-password" required></label><label class="block">{{ __('Confirm New Password') }}<input class="field" type="password" name="password_confirmation" autocomplete="new-password" required></label><button class="button">{{ __('Save') }}</button></form></details>
@slots('account.home')
@endsection
