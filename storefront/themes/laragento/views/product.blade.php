@extends('layout')
@inject('shop', 'App\Shop')
@section('title', (string) $product['meta_title'])
@section('description', (string) ($product['meta_description'] ?: $product['short_description'] ?: $product['description'] ?: $product['name']))
@section('crumbs')@foreach ($parents as $parent) <span>/</span> <a href="/{{ $parent['url'] }}">{{ $parent['name'] }}</a>@endforeach <span>/</span> <b>{{ $product['name'] }}</b>@endsection
@php
    $pictures = array_map(fn ($one) => ['image' => app(App\Pictures::class)->url($one['image']), 'label' => $one['label'] ?: $product['name']], array_values(array_filter($gallery, fn ($one) => ! $one['video'])));
    $main = collect($gallery)->search(fn ($one) => $one['is_main']) ?: 0;
@endphp
@section('body', 'pb-20 lg:pb-0')
@section('content')
<div class="lg:grid lg:grid-cols-[1fr_27rem] lg:gap-14" x-data="product(@js(['pictures' => $pictures, 'main' => $main, 'money' => $money, 'id' => $product['id'], 'stockUrl' => $product['in_stock'] && ! $grouped && config('store.quantity') !== 'no' ? route('stock', $product['id'], false) : null] + ($choice ?? ['attributes' => [], 'variants' => []])))">
    <div class="flex flex-col-reverse gap-4 md:flex-row lg:self-start">
        @if (count($pictures) > 1)
            <div class="flex shrink-0 gap-3 overflow-auto p-1 md:max-h-[44rem] md:flex-col">@foreach ($pictures as $number => $one)
                <button type="button" class="photo w-16 shrink-0 rounded-xl md:w-20" x-on:click="show({{ $number }})" x-bind:class="shown === {{ $number }} && isOwn && 'ring-2 ring-ink'" aria-label="{{ $one['label'] }} {{ $number + 1 }}"><x-picture :url="$one['image']" :widths="[160, 240]" sizes="80px" alt="" width="80" height="100" class="aspect-[4/5] w-full object-contain" loading="lazy" /></button>@endforeach</div>
        @endif
        <div class="photo relative grow rounded-3xl">
            <button type="button" class="block w-full cursor-zoom-in" x-on:click="isZoomed = true" aria-label="{{ __('Zoom') }}"><x-picture :url="$pictures[$main]['image'] ?? ''" :widths="[480, 800, 1200]" sizes="(min-width: 1024px) 45vw, 100vw" bind="picture" :alt="$product['name']" width="800" height="1000" class="aspect-[4/5] max-h-[44rem] w-full object-contain" fetchpriority="high" id="main-picture" /></button>
            @if (count($pictures) > 1)
                <button type="button" class="icon-button absolute left-3 top-1/2 -translate-y-1/2 bg-white/80" x-on:click="turn(-1)" aria-label="{{ __('Previous') }}"><x-icon name="left" /></button>
                <button type="button" class="icon-button absolute right-3 top-1/2 -translate-y-1/2 bg-white/80" x-on:click="turn(1)" aria-label="{{ __('Next') }}"><x-icon name="right" /></button>
            @endif
        </div>
        <div class="fixed inset-0 z-50 flex cursor-zoom-out items-center justify-center bg-white" x-show="isZoomed" x-transition.opacity style="display:none" x-on:click="isZoomed = false" x-on:keydown.escape.window="isZoomed = false" role="dialog" aria-label="{{ $product['name'] }}"><img x-bind:src="picture" alt="" class="max-h-full max-w-full"><button type="button" class="icon-button absolute right-5 top-4 bg-soft" aria-label="{{ __('Close') }}"><x-icon name="close" /></button></div>
    </div>
    <div class="mt-8 lg:sticky lg:top-28 lg:mt-0 lg:self-start">
        <h1 class="title">{{ $product['name'] }}</h1>
        @slots('product.title')
        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1"><div x-show="!variant" class="text-2xl"><x-price :product="$product" /></div>
            <div x-show="variant" style="display:none" class="text-2xl" data-price><b x-bind:class="variant?.old_price && 'text-accent'" x-text="variant?.price"></b> <s class="text-base text-muted" x-text="variant?.old_price"></s></div>
            @if ($options)<div x-show="extra" style="display:none" class="text-base" aria-live="polite">{{ __('With your options:') }} <b x-text="withOptions" data-with-options></b></div>@endif
            <a href="#reviews" class="text-sm text-muted">@if ($product['reviews'])<x-stars :percent="$product['rating']" /> {{ trans_choice(':count Review|:count Reviews', $product['reviews']) }}@else{{ __('Be the first to review this product') }}@endif</a></div>
        @slots('product.price')
        @if ($product['short_description'])<div class="prose mt-4 text-muted">{!! app(App\Pictures::class)->html($product['short_description']) !!}</div>@endif
        @if ($product['tiers'])<ul class="panel mt-4 p-4 text-sm">@foreach ($product['tiers'] as $tier)<li>{{ __('Buy :qty for :price each', ['qty' => $tier['qty'], 'price' => $shop->money($tier['price'])]) }}</li>@endforeach</ul>@endif
        <form method="post" action="{{ route('cart.add') }}" class="mt-6" x-on:submit.prevent="add($el)" @if ($options) x-on:input="count($el)" @endif id="add-to-cart">
            @csrf<input type="hidden" name="product" value="{{ $product['id'] }}">
            @foreach ($choice['attributes'] ?? [] as $attribute)
                <fieldset class="mb-6" data-attribute="{{ $attribute['code'] }}">
                    <legend class="mb-2.5"><b>{{ $attribute['label'] }}</b> <span class="text-muted" x-text="label(@js($attribute['code']))"></span></legend>
                    <div class="flex flex-wrap gap-3">@foreach ($attribute['options'] as $option)
                        <label class="cursor-pointer"><input class="peer sr-only" type="radio" name="options[{{ $attribute['code'] }}]" value="{{ $option['id'] }}" required x-on:change="choose(@js($attribute['code']), {{ $option['id'] }})" x-bind:disabled="!isPossible(@js($attribute['code']), {{ $option['id'] }})">
                            <x-swatch :swatch="$option['swatch']" :label="$option['label']" class="swatch-big" /></label>@endforeach</div>
                </fieldset>
            @endforeach
            <x-options :options="$options" :price="$product['price']" />
            @if ($grouped)
                <table class="mb-4 w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Product Name') }}</th><th class="w-20">{{ __('Qty') }}</th></tr>
                    @foreach ($grouped as $one)<tr class="border-b border-line"><td class="py-2">{{ $one['name'] }}<br><b>@money($one['price'])</b></td><td>@if ($one['in_stock'])<input class="field text-center" type="number" min="0" name="products[{{ $one['id'] }}]" value="{{ (float) $one['qty'] }}" aria-label="{{ __('Qty') }} {{ $one['name'] }}">@else{{ __('Out of stock') }}@endif</td></tr>@endforeach</table>
            @endif
            @slots('product.form')
            @if (in_array($product['type'], ['bundle', 'downloadable', 'giftcard'], true))<p class="note">{{ __('This product can be bought only in Magento.') }}</p>
            @elseif ($product['in_stock'])
                <div class="flex gap-3">
                    @if (! $grouped)<label><span class="sr-only">{{ __('Qty') }}</span><input class="field h-14 w-20 rounded-full text-center font-semibold" type="number" min="1" name="qty" value="1" required></label>@endif
                    <button class="button h-14 grow text-base" x-bind:disabled="isBusy">{{ __('Add to Cart') }}</button>
                </div>
            @endif
        </form>
        <x-saves :id="$product['id']" class="saves-big mt-4 flex flex-wrap gap-3" />
        @foreach (['stock' => __('Notify me when this product is in stock'), 'price' => __('Notify me when the price drops')] as $type => $label)
            @if (($type === 'price' || ! $product['in_stock']) && Laragento\Modules\Alerts::make()->isOn($type, $shop->store()))<form method="post" action="{{ route('alerts.add', [$type, $product['id']]) }}" class="mt-3">@csrf<button class="link text-sm">{{ $label }}</button></form>@endif
        @endforeach
        @slots('product.buttons')
        <p class="mt-4 flex items-center gap-2 text-sm text-muted"><span @class(['h-2 w-2 rounded-full', 'bg-[#15803d]' => $product['in_stock'], 'bg-accent' => ! $product['in_stock']])></span> <span>{{ $product['in_stock'] ? __('In stock') : __('Out of stock') }}<span x-text="left ? ': ' + left.qty : ''" data-left></span></span> · SKU <span x-text="variant?.sku || @js($product['sku'])">{{ $product['sku'] }}</span></p>
        @if (config('store.quantity') === 'warehouses')
            <dl class="panel mt-4 grid grid-cols-[1fr_auto] gap-x-6 gap-y-1 p-4 text-sm" x-show="left?.sources.length" style="display:none" data-warehouses><template x-for="one in left?.sources || []" x-bind:key="one.name"><div class="contents"><dt x-text="one.name"></dt><dd class="text-right font-semibold" x-text="one.qty"></dd></div></template></dl>
        @endif
        <div class="mt-6 border-t border-line">
            @if ($product['description'])<details class="fold" open><summary>{{ __('Details') }}</summary><div class="prose pb-4">{!! app(App\Pictures::class)->html($product['description']) !!}</div></details>@endif
            @if ($attributes)<details class="fold"><summary>{{ __('More Information') }}</summary><dl class="grid grid-cols-[auto_1fr] gap-x-8 gap-y-2 pb-5">@foreach ($attributes as $one)<dt class="text-muted">{{ $one['label'] }}</dt><dd>{{ html_entity_decode($one['value']) }}</dd>@endforeach</dl></details>@endif
            @slots('product.details')
        </div>
    </div>
    @if ($product['in_stock'] && ! $grouped)
        <div class="fixed inset-x-0 bottom-0 z-20 flex items-center gap-4 border-t border-line bg-white p-3 lg:hidden"><span class="grow truncate font-semibold">{{ $product['name'] }}</span><button class="button" form="add-to-cart" x-bind:disabled="isBusy">{{ __('Add to Cart') }}</button></div>
    @endif
</div>
<section class="mt-16 scroll-mt-28 gap-14 border-t border-line pt-12 lg:grid lg:grid-cols-[20rem_1fr]" id="reviews">
    <div><h2 class="text-2xl font-bold">{{ __('Reviews') }}</h2>
        @if ($product['reviews'])<p class="mt-2 text-4xl font-bold">{{ number_format($product['rating'] / 20, 1) }} <span class="text-xl"><x-stars :percent="$product['rating']" /></span></p><p class="text-muted">{{ trans_choice(':count Review|:count Reviews', $product['reviews']) }}</p>
        @else<p class="mt-2 text-muted">{{ __('Be the first to review this product') }}</p>@endif
        <details class="mt-4"><summary class="button-2">{{ __('Write a Review') }}</summary>
            <form method="post" action="{{ route('review', $product['id']) }}" class="mt-5 space-y-4">
                @csrf
                @foreach ($ratings as $rating)<label class="block">{{ $rating['label'] }}<select class="field" name="stars[{{ $rating['code'] }}]" required><option value=""></option>@foreach ([5, 4, 3, 2, 1] as $stars)<option value="{{ $stars }}">{{ str_repeat('★', $stars) }}</option>@endforeach</select></label>@endforeach
                <label class="block">{{ __('Nickname') }}<input class="field" name="nickname" maxlength="128" value="{{ old('nickname') }}" required></label>
                <label class="block">{{ __('Summary') }}<input class="field" name="title" maxlength="255" value="{{ old('title') }}" required></label>
                <label class="block">{{ __('Review') }}<textarea class="field" name="text" rows="3" required>{{ old('text') }}</textarea></label>
                <x-captcha form="review" />
                <button class="button">{{ __('Submit Review') }}</button>
            </form></details></div>
    <div class="mt-8 divide-y divide-line lg:mt-0">
        @foreach ($reviews['items'] as $review)
            <article class="py-6 first:pt-0">@foreach ($review['ratings'] as $rating)<x-stars :percent="$rating['stars'] * 20" />@endforeach
                <h3 class="mt-1 font-bold">{{ $review['title'] }}</h3><p class="mt-1 whitespace-pre-line">{{ $review['text'] }}</p><p class="mt-2 text-sm text-muted">{{ $review['nickname'] }}</p></article>
        @endforeach
    </div>
</section>
@slots('product.bottom')
@foreach ([[__('Related Products'), $related], [__('We found other products you might like!'), $upsell]] as [$title, $items])
    @if ($items)<h2 class="mb-6 mt-16 text-2xl font-bold md:text-3xl">{{ $title }}</h2><ul class="grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 lg:grid-cols-4" x-data="swatches">@foreach (array_slice($items, 0, 4) as $item)<x-card :item="$item" />@endforeach</ul>@endif
@endforeach
@endsection
