@extends('layout')
@inject('shop', 'App\Shop')
@section('title', (string) ($category['meta_title'] ?? $title))
@section('description', ($category['meta_description'] ?? '') ?: ($category['description'] ?? '') ?: ($category['name'] ?? ''))
@section('crumbs')@foreach ($parents as $parent) <span>/</span> <a href="/{{ $parent['url'] }}">{{ $parent['name'] }}</a>@endforeach <span>/</span> <b>{{ $title }}</b>@endsection
@php
    $address = fn (array $change) => request()->url().(($query = array_filter(array_merge(request()->except('p'), $change), fn ($value) => $value !== null && $value !== '' && $value !== [])) ? '?'.http_build_query($query) : '');
    $text = fn ($label) => html_entity_decode($label);
@endphp
@section('content')
<div class="mb-6 max-w-3xl"><h1 class="title">{{ $title }}</h1>
    @if ($category['description'] ?? null)<div class="prose mt-3 text-muted">{!! app(App\Pictures::class)->html($category['description']) !!}</div>@endif</div>
@if ($category['image'] ?? null)<x-picture :url="$category['image']" :widths="[640, 1200, 1600]" sizes="100vw" alt="" class="mb-8 max-h-96 w-full rounded-3xl object-cover" />@endif
@if ($top ?? [])<x-content :parts="$top" />@endif
@if ($category['children'] ?? [])<ul class="mb-8 flex flex-wrap gap-2">@foreach ($category['children'] as $child)<li><a class="button-2 px-4 py-2 text-sm" href="/{{ $child['url'] }}">{{ $child['name'] }}</a></li>@endforeach</ul>@endif
@slots('listing.top')
<div class="lg:grid lg:grid-cols-[15rem_1fr] lg:gap-12" x-data="{ isOpen: false }" x-on:keydown.escape.window="isOpen = false">
    <div class="fixed inset-0 z-40 bg-ink/40 lg:hidden" x-show="isOpen" x-transition.opacity style="display:none" x-on:click="isOpen = false"></div>
    <aside class="fixed inset-y-0 left-0 z-40 hidden w-full max-w-sm overflow-auto bg-white p-6 lg:sticky lg:top-24 lg:z-auto lg:block lg:max-h-[calc(100dvh-7rem)] lg:self-start lg:-ml-1.5 lg:p-0 lg:pl-1.5 lg:pr-2" x-bind:class="isOpen && '!block'" aria-label="{{ __('Shopping Options') }}">
        <div class="mb-2 flex items-center justify-between lg:hidden"><h2 class="text-xl font-bold">{{ __('Shop By') }}</h2><button class="icon-button -mr-3" x-on:click="isOpen = false" aria-label="{{ __('Close') }}"><x-icon name="close" /></button></div>
        @if ($found['price']['max'] > $found['price']['min'])
            <details class="fold" open><summary>{{ __('Price') }}</summary>
                <form class="pb-5" action="{{ request()->url() }}">
                    @foreach (request()->except(['p', 'price']) as $name => $value)@if (is_scalar($value))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif @endforeach
                    <div class="flex items-center gap-2">
                        <input class="field px-2.5 py-2" type="number" min="0" step="any" name="price[from]" aria-label="{{ __('Price from') }}" value="{{ isset($filters['price'][0]) ? round($filters['price'][0] * $rate, 2) : '' }}" placeholder="{{ floor($found['price']['min'] * $rate) }}"><span class="text-muted">–</span>
                        <input class="field px-2.5 py-2" type="number" min="0" step="any" name="price[to]" aria-label="{{ __('Price to') }}" value="{{ isset($filters['price'][1]) ? round($filters['price'][1] * $rate, 2) : '' }}" placeholder="{{ ceil($found['price']['max'] * $rate) }}">
                        <button class="button-2 px-3 py-2">OK</button>
                    </div>
                </form></details>
        @endif
        @foreach ($found['filters'] as $filter)
            @php($isSwatch = isset($filter['options'][0]['swatch']))
            <details class="fold" @if ($isSwatch || isset($filters[$filter['code']])) open @endif>
                <summary>{{ $text($filter['label']) }}</summary>
                <ul @class(['pb-5', 'flex flex-wrap gap-2.5' => $isSwatch, 'space-y-1.5' => ! $isSwatch])>
                    @foreach ($filter['options'] as $option)
                        @php($link = $address([$filter['code'] => implode(',', $option['is_chosen'] ? array_diff((array) $filters[$filter['code']], [$option['id']]) : [...(array) ($filters[$filter['code']] ?? []), $option['id']])]))
                        <li><a rel="nofollow" href="{{ $link }}" @if ($option['is_chosen']) aria-current="true" @endif @class(['flex items-center gap-2 hover:no-underline', 'font-bold' => $option['is_chosen']])>
                            @if ($option['swatch'] ?? null)<x-swatch :swatch="$option['swatch']" :label="$text($option['label']).' ('.$option['count'].')'" @class(['h-7 min-w-7', 'is-chosen' => $option['is_chosen']]) />
                            @else<span @class(['flex h-4 w-4 items-center justify-center rounded border text-[0.625rem]', 'border-ink bg-ink text-white' => $option['is_chosen'], 'border-muted' => ! $option['is_chosen']])>{{ $option['is_chosen'] ? '✓' : '' }}</span>{{ $text($option['label']) }} <span class="ml-auto text-sm font-normal text-muted">{{ $option['count'] }}</span>@endif</a></li>
                    @endforeach
                </ul>
            </details>
        @endforeach
        @slots('listing.filters')
        <button class="button mt-6 w-full lg:hidden" x-on:click="isOpen = false">{{ trans_choice(':count Item|:count Items', $found['total']) }}</button>
    </aside>
    <section>
        <form class="mb-5 flex flex-wrap items-center gap-3" action="{{ request()->url() }}">
            <button type="button" class="button-2 gap-2 px-4 py-2 lg:hidden" x-on:click="isOpen = true"><x-icon name="filter" class="h-5 w-5" /> {{ __('Shop By') }}</button>
            <span class="mr-auto text-muted">{{ trans_choice(':count Item|:count Items', $found['total']) }}</span>
            @foreach (request()->except(['p', 'sort']) as $name => $value)@foreach (is_array($value) ? $value : ['' => $value] as $key => $one)<input type="hidden" name="{{ $name }}{{ is_array($value) ? "[{$key}]" : '' }}" value="{{ is_scalar($one) ? $one : '' }}">@endforeach @endforeach
            <label class="flex items-center gap-2"><span class="hidden text-muted sm:inline">{{ __('Sort By') }}</span> <select class="field w-32 py-2 sm:w-auto" name="sort" aria-label="{{ __('Sort By') }}" onchange="this.form.submit()">@foreach ($sorts as $code => $label)<option value="{{ $code }}" @selected($sort === $code)>{{ __($code === 'position' ? $position : $label) }}</option>@endforeach</select></label>
        </form>
        @if ($filters)
            <ul class="mb-5 flex flex-wrap gap-2" aria-label="{{ __('Now Shopping by') }}">
                @foreach ($found['filters'] as $filter)@foreach ($filter['options'] as $option)@if ($option['is_chosen'])
                    <li><a class="chip" href="{{ $address([$filter['code'] => implode(',', array_diff((array) $filters[$filter['code']], [$option['id']]))]) }}" title="{{ __('Remove This Item') }}">{{ $text($filter['label']) }}: {{ $text($option['label']) }} <span aria-hidden="true">&times;</span></a></li>
                @endif @endforeach @endforeach
                @if (isset($filters['price']))<li><a class="chip" href="{{ $address(['price' => null]) }}" title="{{ __('Remove This Item') }}">@money($filters['price'][0] ?? 0) – {{ isset($filters['price'][1]) ? $shop->money($filters['price'][1]) : '∞' }} <span aria-hidden="true">&times;</span></a></li>@endif
                <li><a class="px-2 py-1.5 text-sm font-semibold underline" href="{{ request()->url().(request('q') ? '?q='.urlencode(request('q')) : '') }}">{{ __('Clear All') }}</a></li>
            </ul>
        @endif
        @if ($found['items'])
            <ul class="grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 xl:grid-cols-3 2xl:grid-cols-4" x-data="swatches" data-chosen="{{ json_encode(array_diff_key($filters, ['price' => 1])) }}">@foreach ($found['items'] as $item)<x-card :item="$item" :eager="$loop->index < 2" />@endforeach</ul>
            @if ($found['pages'] > 1)
                <nav class="mt-12 flex justify-center gap-1.5" aria-label="{{ __('Page') }}">
                    @foreach (range(1, $found['pages']) as $number)@if ($number === 1 || $number === $found['pages'] || abs($number - $found['page']) < 3)
                        <a href="{{ $address(['p' => $number > 1 ? $number : null]) }}" @class(['flex h-11 min-w-11 items-center justify-center rounded-full font-semibold hover:no-underline', 'bg-ink text-white' => $number === $found['page'], 'hover:bg-soft' => $number !== $found['page']]) @if ($number === $found['page']) aria-current="page" @endif>{{ $number }}</a>@endif @endforeach
                </nav>
            @endif
        @else<p class="panel text-center">{{ $category ? __("We can't find products matching the selection.") : __('Your search returned no results.') }}</p>@endif
        @slots('listing.bottom')
    </section>
</div>
@endsection
