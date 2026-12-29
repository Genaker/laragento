@extends('account.frame')
@section('title', __('Order # :number', ['number' => $order['number']]))
@section('account')
<p class="mb-3"><a class="link" href="{{ route('company') }}">← {{ __('My Company') }}</a></p>
<p class="mb-3">{{ $customer->firstname }} {{ $customer->lastname }}, {{ $customer->email }}</p>
<x-order :order="$order" />
@endsection
