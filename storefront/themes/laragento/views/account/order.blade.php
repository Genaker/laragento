@extends('account.frame')
@section('title', __('Order # :number', ['number' => $order['number']]))
@section('account')
<x-order :order="$order" can-repeat />
@endsection
