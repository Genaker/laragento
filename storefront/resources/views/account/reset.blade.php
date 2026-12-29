@extends('layout')
@section('title', __('Set a New Password'))
@section('content')
<h1 class="mb-6 title">{{ __('Set a New Password') }}</h1>
{{-- without an action it goes to the same address, with its signature --}}
<form method="post" class="max-w-md space-y-4">@csrf
    <label class="block">{{ __('New Password') }}<input class="field" type="password" name="password" autocomplete="new-password" required></label>
    <label class="block">{{ __('Confirm New Password') }}<input class="field" type="password" name="password_confirmation" autocomplete="new-password" required></label>
    <button class="button">{{ __('Set a New Password') }}</button></form>
@endsection
