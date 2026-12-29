@extends('layout')
@section('title', __('Request an Account'))
@section('content')
<h1 class="mb-3 title">{{ __('Request an Account') }}</h1>
<p class="mb-6 max-w-lg text-muted">{{ __('We look at every request. When your account is ready, you get an email with a link to set your password.') }}</p>
<form method="post" action="{{ route('create') }}" class="max-w-lg space-y-4">@csrf
    @foreach (['firstname' => [__('First Name'), 'given-name', true], 'lastname' => [__('Last Name'), 'family-name', true], 'email' => [__('Email'), 'email', true], 'company' => [__('Company'), 'organization', false], 'telephone' => [__('Phone Number'), 'tel', false]] as $field => [$label, $complete, $isRequired])
    <label class="block">{{ $label }}<input class="field" name="{{ $field }}" type="{{ $field === 'email' ? 'email' : 'text' }}" value="{{ old($field) }}" maxlength="255" autocomplete="{{ $complete }}" @required($isRequired)></label>
    @endforeach
    <label class="block">{{ __('Message') }}<textarea class="field" name="message" rows="4" maxlength="5000">{{ old('message') }}</textarea></label>
    <x-captcha form="register" />
    <button class="button">{{ __('Send the Request') }}</button></form>
@endsection
