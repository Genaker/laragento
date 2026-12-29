@extends('layout')
@section('title', __('Create New Customer Account'))
@section('content')
<h1 class="mb-6 title">{{ __('Create New Customer Account') }}</h1>
<form method="post" action="{{ route('create') }}" class="max-w-lg space-y-4">@csrf
    <label class="block">{{ __('First Name') }}<input class="field" name="firstname" value="{{ old('firstname') }}" autocomplete="given-name" required></label>
    <label class="block">{{ __('Last Name') }}<input class="field" name="lastname" value="{{ old('lastname') }}" autocomplete="family-name" required></label>
    <label class="block">{{ __('Email') }}<input class="field" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required></label>
    <label class="block">{{ __('Password') }}<input class="field" type="password" name="password" autocomplete="new-password" required></label>
    <label class="block">{{ __('Confirm Password') }}<input class="field" type="password" name="password_confirmation" autocomplete="new-password" required></label>
    <x-captcha form="register" />
    @slots('register.form')
    <button class="button">{{ __('Create an Account') }}</button></form>
@endsection
