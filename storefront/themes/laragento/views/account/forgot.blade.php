@extends('layout')
@section('title', __('Forgot Your Password?'))
@section('content')
<h1 class="mb-6 title">{{ __('Forgot Your Password?') }}</h1>
<form method="post" action="{{ route('forgot') }}" class="max-w-md space-y-4">@csrf<p>{{ __('Please enter your email address below to receive a password reset link.') }}</p>
    <label class="block">{{ __('Email') }}<input class="field" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required></label>
    <x-captcha form="forgot" />
    <button class="button">{{ __('Reset My Password') }}</button></form>
@endsection
