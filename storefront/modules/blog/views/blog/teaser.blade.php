{{-- a post in a list --}}
<article class="flex flex-col gap-4 sm:flex-row">
    @if ($picture = $blog->image($post['image']))<a class="shrink-0 sm:w-56" href="{{ $blog->address($post['url_key']) }}" tabindex="-1" aria-hidden="true"><img class="aspect-[3/2] w-full rounded-2xl object-cover" src="{{ $picture }}" alt="" width="448" height="299" @if ($loop->first ?? false) fetchpriority="high" @else loading="lazy" @endif></a>@endif
    <div>
        <h2 class="text-xl font-bold"><a class="hover:underline" href="{{ $blog->address($post['url_key']) }}">{{ $post['title'] }}</a></h2>
        <p class="mt-1 text-sm text-muted"><time datetime="{{ substr($post['published_at'], 0, 10) }}">{{ $blog->day($post['published_at']) }}</time>@if ($post['author']) · {{ $post['author'] }}@endif</p>
        @if ($post['short_content'])<p class="mt-3">{{ $post['short_content'] }}</p>@endif
        <p class="mt-3"><a class="link" href="{{ $blog->address($post['url_key']) }}" aria-label="{{ __('Read more') }}: {{ $post['title'] }}">{{ __('Read more') }}</a></p>
    </div>
</article>
