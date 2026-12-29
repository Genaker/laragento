@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Companies') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
@include('b2b.websites')
@php($canPrice = app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="space-y-4 rounded-2xl bg-white p-6"><form method="post" action="{{ route('admin.companies.rename', $company->id) }}" class="flex items-end gap-2">@csrf @method('put')<label class="grow">{{ __('Name') }}<input class="field" name="name" maxlength="255" value="{{ $company->name }}" required></label><button class="button-2">{{ __('Save') }}</button></form>
        @if ($canPrice)<form method="post" action="{{ route('admin.companies.remove', $company->id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove the company and its prices?') }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form>@endif</section>
    <section class="rounded-2xl bg-white p-6 lg:col-span-2"><h2 class="mb-2 font-semibold">{{ __('Customers') }}: {{ count($customers) }}</h2>
        <ul class="mb-4 space-y-2">@foreach ($customers as $one)<li class="flex justify-between gap-4"><span><a class="link" href="{{ route('admin.show', ['customers', $one->entity_id]) }}">{{ $one->email }}</a> {{ $one->firstname }} {{ $one->lastname }} @if ($one->is_supervisor)<x-badge tone="good">{{ __('Supervisor') }}</x-badge>@endif</span>
            <span class="flex shrink-0 gap-4"><form method="post" action="{{ route('admin.companies.supervise', [$company->id, $one->entity_id]) }}">@csrf @method('put')<input type="hidden" name="on" value="{{ $one->is_supervisor ? 0 : 1 }}"><button class="link">{{ $one->is_supervisor ? __('Not a supervisor') : __('Make a supervisor') }}</button></form>
            <form method="post" action="{{ route('admin.companies.assign', $one->entity_id) }}">@csrf @method('put')<button class="link">{{ __('Remove') }}</button></form></span></li>@endforeach</ul>
        <p class="mb-4 text-sm text-muted">{{ __('A supervisor sees the orders of the whole company in the account, adds new customers to it and removes them.') }}</p>
        <form method="post" action="{{ route('admin.companies.join', $company->id) }}" class="flex max-w-xl items-end gap-3">@csrf<label class="grow">{{ __('Email of the customer') }}<input class="field" name="email" type="email" value="{{ old('email') }}" required></label><button class="button">{{ __('Add') }}</button></form></section>
    @include('b2b.rules')
    @if ($canPrice && app(App\B2B\CustomerPrices::class)->isOn())@include('b2b.prices', ['owner' => 'company', 'ownerId' => $company->id])@endif
    @if ($canPrice && app(App\B2B\CustomerCatalog::class)->isOn())@include('b2b.catalog', ['owner' => 'company', 'ownerId' => $company->id])@endif
</div>
@endsection
