@props(['items', 'text', 'total'])
{{-- under the search field, while the visitor is typing --}}
@forelse ($items as $item)
    <a href="/{{ $item['url'] }}" class="flex items-center gap-4 rounded-xl p-2 hover:bg-soft hover:no-underline"><span class="photo w-14 shrink-0 rounded-lg"><x-picture :url="$item['image']" :widths="[80, 160]" sizes="56px" alt="" width="56" height="70" class="aspect-[4/5] w-full object-contain" /></span>
        <span class="grow font-semibold">{{ $item['name'] }}</span><x-price :product="$item" /></a>
@empty<p class="p-3 text-muted">{{ __('Your search returned no results.') }}</p>@endforelse
@if ($total > count($items))<a href="{{ route('search', ['q' => $text]) }}" class="mt-2 block p-3 text-center font-semibold">{{ __('Show all :count', ['count' => $total]) }}</a>@endif
