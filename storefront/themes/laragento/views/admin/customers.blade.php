@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Customers') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="rounded-2xl bg-white p-6"><dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">@foreach (['ID' => $customer['id'], __('Email') => $customer['email'], __('Group') => $group, __('Website') => $website, __('Registered') => App\Admin\Grid::time($customer['created_at']), __('Newsletter') => $customer['is_subscribed'] ? __('Yes') : __('No'), __('Active') => $customer['is_active'] ? __('Yes') : __('No')] as $label => $value)<dt class="text-muted">{{ $label }}</dt><dd class="break-words">{{ $value }}</dd>@endforeach</dl>
        @if (app(App\Enterprise\CustomerPrices::class)->isOn())<form method="post" action="{{ route('admin.companies.assign', $customer['id']) }}" class="mt-4 flex items-end gap-2">@csrf @method('put')<label class="grow">{{ __('Company') }}<input class="field" name="company" value="{{ old('company', app(App\Enterprise\Companies::class)->ofCustomer($customer['id'])?->name) }}"></label><button class="button-2">{{ __('Save') }}</button></form>@endif
        @foreach (array_intersect(['store-credit', 'points'], config('enterprise.on')) as $kind)<form method="post" action="{{ route('admin.balances.customer', [$customer['id'], $kind]) }}" class="mt-3">@csrf<button class="button-2">{{ $kind === 'points' ? __('Points') : __('Store credit') }}</button></form>@endforeach</section>
    <section class="space-y-4 rounded-2xl bg-white p-6"><h2 class="font-semibold">{{ __('Address Book') }}</h2>@forelse ($addresses as $address)<x-lines :address="$address" />@empty<p class="text-muted">{{ __('Nothing is found') }}</p>@endforelse</section>
    <section class="rounded-2xl bg-white p-6"><h2 class="mb-2 font-semibold">{{ __('Orders') }}: {{ $orders['total'] }}</h2><ul class="space-y-2">@foreach ($orders['items'] as $order)<li class="flex justify-between gap-4"><a class="link" href="{{ isset($ids[$order['number']]) ? route('admin.show', ['orders', $ids[$order['number']]]) : route('admin.grid', ['orders', 'filter[increment_id]' => $order['number']]) }}">#{{ $order['number'] }}</a><span class="text-muted">{{ $order['date'] }}</span><b>{{ App\Admin\Grid::money($order['grand_total'], $order['currency']) }}</b></li>@endforeach</ul></section>
    @if (app(App\Enterprise\CustomerPrices::class)->isOn() && app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))@include('admin.prices', ['owner' => 'customer', 'ownerId' => $customer['id']])@endif
</div>
@endsection
