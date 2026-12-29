@props(['item', 'eager' => false])
{{-- colors and sizes come later, see "swatches" in store.js; a card that is not at the top of the page comes to life later too --}}
<li class="card group flex flex-col" x-data="card({{ $item['id'] }}, @js($item['type']), @js($item['must_choose']))" data-product="{{ $item['id'] }}" @if (! $eager) x-ignore data-later @endif>
    <div class="photo relative">
        <a href="/{{ $item['url'] }}" class="block" tabindex="-1" aria-hidden="true">
            <x-picture :url="$item['image']" :widths="[240, 320, 480, 640]" sizes="(min-width: 1536px) 22vw, (min-width: 1280px) 30vw, (min-width: 768px) 45vw, 46vw" bind="image" alt="" width="400" height="500" :loading="$eager ? 'eager' : 'lazy'" :fetchpriority="$eager ? 'high' : 'auto'" class="{{ Arr::toCssClasses(['aspect-[4/5] w-full object-contain transition duration-500', 'md:group-hover:opacity-0' => $item['second_image']]) }}" :x-bind:class="$item['second_image'] ? 'image && \'md:!opacity-100\'' : null" />
            @if ($item['second_image'])<x-picture :url="$item['second_image']" :widths="[240, 320, 480, 640]" sizes="(min-width: 1536px) 22vw, (min-width: 1280px) 30vw, 45vw" x-show="!image" alt="" width="400" height="500" loading="lazy" class="absolute inset-0 hidden h-full w-full object-contain opacity-0 transition duration-500 md:block md:group-hover:opacity-100" />@endif
        </a>
        @if ($item['old_price'])<span class="badge absolute left-3 top-3 h-6 px-2">&minus;{{ round(100 - $item['price'] / $item['old_price'] * 100) }}%</span>@endif
        <x-saves :id="$item['id']" class="absolute right-2 top-2 flex flex-col gap-1.5" />
        @slots('card.photo')
        @if ($item['in_stock'])
            <form method="post" action="{{ route('cart.add') }}" class="absolute bottom-2 right-2 transition duration-300 md:inset-x-3 md:bottom-3 md:translate-y-2 md:opacity-0 md:group-focus-within:translate-y-0 md:group-focus-within:opacity-100 md:group-hover:translate-y-0 md:group-hover:opacity-100" x-on:submit.prevent="add($el, '/{{ $item['url'] }}')">
                @csrf<input type="hidden" name="product" value="{{ $item['id'] }}">
                <button class="button h-11 w-11 p-0 text-sm md:w-full" x-bind:disabled="isBusy"><x-icon name="bag" class="h-5 w-5 md:hidden" /><span class="sr-only md:not-sr-only">{{ __('Add to Cart') }}</span></button>
            </form>
        @else<span class="absolute left-3 top-3 rounded-full bg-white px-3 py-1 text-xs font-semibold">{{ __('Out of stock') }}</span>@endif
    </div>
    @if ($item['type'] === 'configurable')
        <div class="mt-3 min-h-14 space-y-2"><template x-for="attribute in ordered" x-bind:key="attribute.code">
            <div class="flex flex-wrap gap-1.5"><template x-for="option in attribute.options" x-bind:key="option.id">
                <button type="button" class="swatch" x-on:click="choose(attribute.code, option.id)" x-bind:class="{ 'is-chosen': chosen[attribute.code] === option.id, 'is-text': caption(option) }" x-bind:disabled="!isPossible(attribute.code, option.id)" x-bind:style="look(option)" x-bind:title="option.label" x-bind:aria-label="option.label" x-bind:aria-pressed="chosen[attribute.code] === option.id" x-text="caption(option)"></button>
            </template></div>
        </template></div>
    @endif
    <a href="/{{ $item['url'] }}" class="mt-2 font-semibold leading-snug">{{ $item['name'] }}</a>
    <x-price :product="$item" />
    @slots('card.price')
    {{ $slot }}
    @if ($item['reviews'])<div class="mt-0.5 text-sm text-muted"><x-stars :percent="$item['rating']" /> {{ $item['reviews'] }}</div>@endif
</li>
