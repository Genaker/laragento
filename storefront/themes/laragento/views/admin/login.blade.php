@extends('admin.layout')
@section('title', __('Sign In'))
@section('content')
<div class="mx-auto mt-[12vh] max-w-sm rounded-2xl bg-white p-8">
    <h1 class="mb-1 text-2xl font-bold">{{ __('Admin') }}</h1>
    <form method="post" action="{{ route('admin.login') }}" class="space-y-4">@csrf<p class="text-muted">{{ __('The same name and password as in the admin panel of Magento') }}</p>
        <label class="block">{{ __('Username') }}<input class="field" name="username" value="{{ old('username') }}" autocomplete="username" required autofocus></label>
        <label class="block">{{ __('Password') }}<input class="field" type="password" name="password" autocomplete="current-password" required></label>
        <button class="button w-full">{{ __('Sign In') }}</button></form>
</div>
@endsection
