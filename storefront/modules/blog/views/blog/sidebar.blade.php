{{-- next to the list and to a post: the search, the categories, the newest posts and the tags --}}
<aside class="space-y-8">
    <form action="{{ $blog->address() }}" role="search" class="flex gap-2"><input class="field" type="search" name="q" value="{{ $search ?? '' }}" maxlength="100" placeholder="{{ __('Search in the blog') }}" aria-label="{{ __('Search in the blog') }}"><button class="button-2">{{ __('Search') }}</button></form>
    @if ($categories = $blog->categories())<nav aria-label="{{ __('Categories') }}"><h2 class="mb-3 font-semibold">{{ __('Categories') }}</h2>
        <ul class="space-y-2">@foreach ($categories as $one)<li><a class="hover:underline" href="{{ $blog->address("category/{$one['url_key']}") }}">{{ $one['name'] }}</a></li>@endforeach</ul></nav>@endif
    @if ($recent = $blog->recent())<nav aria-label="{{ __('Recent posts') }}"><h2 class="mb-3 font-semibold">{{ __('Recent posts') }}</h2>
        <ul class="space-y-2">@foreach ($recent as $one)<li><a class="hover:underline" href="{{ $blog->address($one['url_key']) }}">{{ $one['title'] }}</a></li>@endforeach</ul></nav>@endif
    @if (count($months = $blog->months()) > 1)<nav aria-label="{{ __('Archive') }}"><h2 class="mb-3 font-semibold">{{ __('Archive') }}</h2>
        <ul class="space-y-2">@foreach ($months as $month => $count)<li><a class="hover:underline" href="{{ $blog->address("archive/{$month}") }}">{{ $blog->month($month) }}</a> <span class="text-muted">{{ $count }}</span></li>@endforeach</ul></nav>@endif
    @if ($tags = $blog->tags())<nav aria-label="{{ __('Tags') }}"><h2 class="mb-3 font-semibold">{{ __('Tags') }}</h2>
        <ul class="flex flex-wrap gap-2">@foreach ($tags as $one)<li><a class="rounded-full border border-line px-3 py-1 text-sm hover:border-ink" href="{{ $blog->address("tag/{$one['url_key']}") }}">{{ $one['name'] }}</a></li>@endforeach</ul></nav>@endif
    @if (config('blog.feed'))<p><a class="link" href="{{ $blog->address('feed') }}">RSS</a></p>@endif
</aside>
