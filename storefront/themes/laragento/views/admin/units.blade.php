@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Units of sale') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $sku }}: {{ $title }}</h1>
<section class="rounded-2xl bg-white p-6"><p>{{ __('Pieces in it') }}: <b>{{ (float) $unit->qty }}</b></p>@if ($unit->price !== null)<p>{{ __('Price of a piece') }}: <b>{{ App\Admin\Grid::money((float) $unit->price) }}</b></p>@endif
    <p class="mt-4"><a class="link" href="{{ route('admin.show', ['products', $unit->product_id]) }}#units">{{ __('Change it on the page of the product') }}</a></p></section>
@endsection
