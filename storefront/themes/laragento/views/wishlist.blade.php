@extends('layout')
@section('title', __('Wish list: :name', ['name' => $name]))
@section('content')
<h1 class="title mb-2">{{ __('Wish list: :name', ['name' => $name]) }}</h1>
@if ($items)
<p class="mb-8 text-muted">{{ trans_choice(':count Item|:count Items', count($items)) }}</p>
<ul class="grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 lg:grid-cols-4" x-data="swatches">@foreach ($items as $item)<x-card :item="$item" :eager="$loop->index < 2">@if ($item['qty'] > 1)<p class="mt-0.5 text-sm text-muted">{{ __('Wanted: :qty', ['qty' => $item['qty']]) }}</p>@endif</x-card>@endforeach</ul>
@else<p class="mt-6">{{ __('There is nothing in this list yet.') }}</p>@endif
@endsection
