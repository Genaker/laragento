@props(['one'])
{{-- one point of the menu: on a phone it opens under itself, on a wide screen as a panel under the header --}}
@php($isHere = str_starts_with(request()->path(), \Illuminate\Support\Str::before((string) $one['url'], '.html')))
<li class="group border-b border-line lg:border-0">
    <a href="/{{ $one['url'] }}" @class(['block py-3 text-lg font-semibold hover:no-underline lg:px-3.5 lg:py-6 lg:text-[0.9375rem]', 'lg:shadow-[inset_0_-2px_0_#17181c]' => $isHere])>{{ $one['name'] }}</a>
    @if ($one['children'])
        <div class="border-line bg-white pb-4 lg:invisible lg:absolute lg:inset-x-0 lg:top-full lg:border-y lg:py-10 lg:opacity-0 lg:transition lg:group-focus-within:visible lg:group-focus-within:opacity-100 lg:group-hover:visible lg:group-hover:opacity-100">
            <ul class="wrap grid gap-x-10 gap-y-4 px-0 sm:grid-cols-3 lg:grid-cols-5 lg:px-8">
                @foreach ($one['children'] as $two)
                    <li><a href="/{{ $two['url'] }}" class="font-semibold">{{ $two['name'] }}</a>
                        @if ($two['children'])<ul class="mt-2 space-y-1.5 text-muted">@foreach ($two['children'] as $three)<li><a href="/{{ $three['url'] }}" class="hover:text-ink">{{ $three['name'] }}</a></li>@endforeach</ul>@endif</li>
                @endforeach
            </ul>
        </div>
    @endif
</li>
