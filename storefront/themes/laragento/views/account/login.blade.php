@extends('layout')
@section('title', __('Customer Login'))
@section('content')
<h1 class="mb-6 title">{{ __('Customer Login') }}</h1>
<div class="grid gap-10 md:grid-cols-2">
    <form method="post" action="{{ route('login') }}" class="space-y-4">@csrf<h2 class="border-b border-line pb-2 text-lg font-semibold">{{ __('Registered Customers') }}</h2>
        <label class="block">{{ __('Email') }}<input class="field" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required></label>
        <label class="block">{{ __('Password') }}<input class="field" type="password" name="password" autocomplete="current-password" required></label>
        <x-captcha form="login" />
        @slots('login.form')
        <div class="flex items-center gap-6"><button class="button">{{ __('Sign In') }}</button><a class="underline" href="{{ route('forgot') }}">{{ __('Forgot Your Password?') }}</a></div></form>
    <div><x-place name="customer.login.container" /><h2 class="border-b border-line pb-2 text-lg font-semibold">{{ __('New Customers') }}</h2><p class="my-4">{{ __('Creating an account has many benefits: check out faster, keep more than one address, track orders and more.') }}</p><a href="{{ route('create') }}" class="button">{{ __('Create an Account') }}</a></div>
</div>
@endsection
