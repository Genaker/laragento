@extends('layout')
@section('title', __('Contact Us'))
@section('content')
<h1 class="mb-6 title">{{ __('Contact Us') }}</h1>
<form method="post" action="{{ route('contact') }}" class="max-w-lg space-y-4">@csrf<p>{{ __("Jot us a note and we'll get back to you as quickly as possible.") }}</p>
    <label class="block">{{ __('Name') }}<input class="field" name="name" value="{{ old('name', trim($customer?->firstname.' '.$customer?->lastname)) }}" maxlength="255" autocomplete="name" required></label>
    <label class="block">{{ __('Email') }}<input class="field" type="email" name="email" value="{{ old('email', $customer?->email) }}" autocomplete="email" required></label>
    <label class="block">{{ __('Phone Number') }}<input class="field" type="tel" name="telephone" value="{{ old('telephone') }}" maxlength="100" autocomplete="tel"></label>
    <label class="block">{{ __('What’s on your mind?') }}<textarea class="field" name="comment" rows="5" maxlength="10000" required>{{ old('comment') }}</textarea></label>
    <div hidden><input name="hideit" autocomplete="off" tabindex="-1" aria-hidden="true"></div>
    <x-captcha form="contact" />
    <button class="button">{{ __('Submit') }}</button></form>
@endsection
