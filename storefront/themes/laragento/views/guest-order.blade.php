@extends('layout')
@section('title', __('Order # :number', ['number' => $order['number']]))
@section('content')
<h1 class="mb-5 title">@yield('title')</h1>
<x-order :order="$order" />
<p class="mt-8"><a class="link" href="{{ route('guest.form') }}">{{ __('Find another order') }}</a></p>
@endsection
