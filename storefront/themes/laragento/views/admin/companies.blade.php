@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Companies') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
@php($canPrice = app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="space-y-4 rounded-2xl bg-white p-6"><form method="post" action="{{ route('admin.companies.rename', $company->id) }}" class="flex items-end gap-2">@csrf @method('put')<label class="grow">{{ __('Name') }}<input class="field" name="name" maxlength="255" value="{{ $company->name }}" required></label><button class="button-2">{{ __('Save') }}</button></form>
        @if ($canPrice)<form method="post" action="{{ route('admin.companies.remove', $company->id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove the company and its prices?') }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form>@endif</section>
    <section class="rounded-2xl bg-white p-6 lg:col-span-2"><h2 class="mb-2 font-semibold">{{ __('Customers') }}: {{ count($customers) }}</h2>
        <ul class="mb-4 space-y-2">@foreach ($customers as $one)<li class="flex justify-between gap-4"><span><a class="link" href="{{ route('admin.show', ['customers', $one->entity_id]) }}">{{ $one->email }}</a> {{ $one->firstname }} {{ $one->lastname }}</span><form method="post" action="{{ route('admin.companies.assign', $one->entity_id) }}">@csrf @method('put')<button class="link">{{ __('Remove') }}</button></form></li>@endforeach</ul>
        <form method="post" action="{{ route('admin.companies.join', $company->id) }}" class="flex max-w-xl items-end gap-3">@csrf<label class="grow">{{ __('Email of the customer') }}<input class="field" name="email" type="email" value="{{ old('email') }}" required></label><button class="button">{{ __('Add') }}</button></form></section>
    @if ($canPrice)@include('admin.prices', ['owner' => 'company', 'ownerId' => $company->id])@endif
</div>
@endsection
