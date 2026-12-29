@extends('layout')
@section('title', __('Orders and Returns'))
@section('content')
<h1 class="mb-6 title">{{ __('Orders and Returns') }}</h1>
<form method="post" action="{{ route('guest.form') }}" class="max-w-md space-y-4">@csrf<p>{{ __('See where your order is without an account. The number is in the e-mail about the order.') }}</p>
    <label class="block">{{ __('Order number') }}<input class="field" name="number" value="{{ old('number') }}" autocomplete="off" required></label>
    <label class="block">{{ __('Billing Last Name') }}<input class="field" name="lastname" value="{{ old('lastname') }}" autocomplete="family-name" required></label>
    <label class="block">{{ __('Email or billing postcode') }}<input class="field" name="proof" value="{{ old('proof') }}" autocomplete="email" required></label>
    <x-captcha form="order" />
    <button class="button">{{ __('Continue') }}</button></form>
@endsection
