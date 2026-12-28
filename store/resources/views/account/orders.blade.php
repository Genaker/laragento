@extends('account.frame')
@section('title', __('My Orders'))
@section('account')<x-orders :orders="$orders" />
@if ($orders['pages'] > 1)<nav class="mt-4 flex gap-2">@foreach (range(1, $orders['pages']) as $number)<a href="{{ route('orders', ['p' => $number]) }}" @class(['font-bold text-ink' => $number === $orders['page']])>{{ $number }}</a>@endforeach</nav>@endif @endsection
