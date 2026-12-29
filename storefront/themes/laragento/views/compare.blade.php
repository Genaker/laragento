@extends('layout')
@section('title', __('Compare Products'))
@section('crumbs') <span>/</span> <b>{{ __('Compare Products') }}</b>@endsection
@section('content')
<h1 class="title mb-8">{{ __('Compare Products') }}</h1>
@if ($products)
<div x-data="{ isShort: false }">
    <div class="mb-4 flex flex-wrap items-center gap-x-6 gap-y-2">
        @if (count($products) > 1)<label class="flex cursor-pointer items-center gap-2"><input type="checkbox" class="h-4 w-4" x-model="isShort"> {{ __('Only differences') }}</label>@endif
        <form method="post" action="{{ route('compare.clear') }}">@csrf @method('delete')<button class="link">{{ __('Clear All') }}</button></form>
    </div>
    <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ __('Compare Products') }}">
        <table class="compare">
            <thead><tr><td></td>@foreach ($products as $one)<th scope="col" data-sku="{{ $one['sku'] }}">
                <div class="photo relative"><a href="/{{ $one['url'] }}" tabindex="-1" aria-hidden="true"><x-picture :url="$one['image']" :widths="[240, 320, 480]" sizes="15rem" alt="" width="400" height="500" :loading="$loop->index < 3 ? 'eager' : 'lazy'" class="aspect-[4/5] w-full object-contain" /></a>
                    <form method="post" action="{{ route('compare.remove', $one['id']) }}" class="absolute right-2 top-2">@csrf @method('delete')<button class="save" aria-label="{{ __('Remove') }} {{ $one['name'] }}" title="{{ __('Remove') }}"><x-icon name="close" /></button></form></div>
                <a href="/{{ $one['url'] }}" class="mt-3 block font-semibold leading-snug">{{ $one['name'] }}</a>
            </th>@endforeach</tr></thead>
            <tbody>
                <tr><th scope="row">{{ __('Price') }}</th>@foreach ($products as $one)<td><x-price :product="$one" /></td>@endforeach</tr>
                <tr><th scope="row"><span class="sr-only">{{ __('Add to Cart') }}</span></th>@foreach ($products as $one)<td>
                    @if (! $one['in_stock']){{ __('Out of stock') }}
                    @elseif ($one['must_choose'])<a href="/{{ $one['url'] }}" class="button-2 w-full">{{ __('Choose options') }}</a>
                    @else<form method="post" action="{{ route('cart.add') }}" x-data="card({{ $one['id'] }}, @js($one['type']), false)" x-on:submit.prevent="add($el, @js('/'.$one['url']))">@csrf<input type="hidden" name="product" value="{{ $one['id'] }}"><button class="button w-full" x-bind:disabled="isBusy">{{ __('Add to Cart') }}</button></form>@endif</td>@endforeach</tr>
                @if (array_filter(array_column($products, 'reviews')))<tr><th scope="row">{{ __('Reviews') }}</th>@foreach ($products as $one)<td>@if ($one['reviews'])<x-stars :percent="$one['rating']" /> {{ $one['reviews'] }}@else&mdash;@endif</td>@endforeach</tr>@endif
                @foreach ($attributes as $row)
                    <tr @if (count($row['values']) === count($products) && count(array_unique($row['values'])) === 1) x-show="!isShort" @endif><th scope="row">{{ $row['label'] }}</th>
                        @foreach ($products as $one)<td>@if (! isset($row['values'][$one['id']]))&mdash;@elseif ($row['is_html'])<div class="prose">{!! app(App\Pictures::class)->html($row['values'][$one['id']]) !!}</div>@else{{ __(html_entity_decode($row['values'][$one['id']])) }}@endif</td>@endforeach</tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@else<p>{{ __('You have no items to compare.') }}</p>@endif
@endsection
