@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ $name === 'balances' ? __('Balances') : __('Gift cards') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }} <x-badge :tone="$balance->is_active ? 'good' : 'gray'">{{ $balance->is_active ? __('Enabled') : __('Disabled') }}</x-badge></h1>
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="space-y-5 rounded-2xl bg-white p-6"><p class="text-3xl font-bold">{{ app(Laragento\Balances\Balances::class)->text($balance->kind, $balance->amount) }}</p>
        <x-facts :facts="[__('Email') => $balance->email, __('Until') => $format->time($balance->expires_at)]" />
        @if ($balance->customer_id)<a class="link" href="{{ route('admin.show', ['customers', $balance->customer_id]) }}">{{ __('Customer') }}</a>@endif
        <form method="post" action="{{ route('admin.balances.change', $balance->id) }}" class="space-y-3">@csrf
            <label class="block">{{ __('Add or take (with a minus)') }}<input class="field" name="amount" type="number" step="{{ $balance->kind === 'points' ? 1 : 0.01 }}" required></label>
            <label class="block">{{ __('Comment') }}<input class="field" name="comment" maxlength="255" required></label><button class="button">{{ __('Save') }}</button></form>
        <form method="post" action="{{ route('admin.balances.change', $balance->id) }}">@csrf<input type="hidden" name="active" value="{{ $balance->is_active ? 0 : 1 }}"><button class="button-2">{{ $balance->is_active ? __('Disable') : __('Enable') }}</button></form></section>
    <section class="overflow-x-auto rounded-2xl bg-white p-6 lg:col-span-2"><h2 class="mb-2 font-semibold">{{ __('History') }}</h2>@include('enterprise.changes', ['kind' => $balance->kind, 'isAdmin' => true])</section>
</div>
@endsection
