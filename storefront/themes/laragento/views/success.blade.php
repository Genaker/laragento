@extends('layout')
@inject('shop', 'App\Shop')
@section('title', __('Thank you for your purchase!'))
@section('content')
<h1 class="mb-4 title">{{ __('Thank you for your purchase!') }}</h1>
<p>{{ __('Your order number is:') }} @if ($shop->customer())<a href="{{ route('order', $number) }}"><b>{{ $number }}</b></a>@else<b>{{ $number }}</b>@endif</p>
@if (! $isPaid)<p class="mt-2">{{ __('The order is pending until the money comes.') }}</p>@endif
<p class="mt-2 text-muted">{{ __('The order is in Magento now: Sales > Orders.') }}</p>
@slots('order.success')
<a href="{{ route('home') }}" class="button mt-6">{{ __('Continue Shopping') }}</a>
@endsection
