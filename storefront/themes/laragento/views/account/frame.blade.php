@extends('layout')
@section('content')
<div class="gap-8 md:flex"><nav class="mb-6 shrink-0 md:w-56">
    @php($hasAlerts = array_filter(['stock', 'price'], fn ($type) => Laragento\Modules\Alerts::make()->isOn($type, app(App\Shop::class)->store())))
    @foreach (['account' => __('My Account'), 'orders' => __('My Orders'), 'wishlist' => __('My Wish List'), 'addresses' => __('Address Book')] + ($hasAlerts ? ['alerts' => __('My Product Alerts')] : []) as $route => $label)<a href="{{ route($route) }}" @class(['block border-l-2 px-4 py-2 hover:no-underline', 'border-ink font-semibold' => request()->routeIs($route), 'border-transparent' => ! request()->routeIs($route)])>{{ $label }}</a>@endforeach
    @slots('account.menu')
</nav><section class="grow"><h1 class="mb-5 title">@yield('title')</h1>@yield('account')</section></div>
@endsection
