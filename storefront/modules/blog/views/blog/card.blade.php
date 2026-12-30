{{-- a post as a card with its picture on top: the home page, a product, "Read also" --}}
<article class="group flex flex-col overflow-hidden rounded-2xl border border-line bg-white">
    @if ($picture = $blog->image($post['image']))<a href="{{ $blog->address($post['url_key']) }}" tabindex="-1" aria-hidden="true"><img class="aspect-[16/9] w-full object-cover" src="{{ $picture }}" alt="" width="640" height="360" loading="lazy"></a>@endif
    <div class="flex grow flex-col p-5">
        <p class="text-sm text-muted"><time datetime="{{ substr($post['published_at'], 0, 10) }}">{{ $blog->day($post['published_at']) }}</time></p>
        <h3 class="mt-1 text-lg font-bold leading-snug"><a class="group-hover:underline" href="{{ $blog->address($post['url_key']) }}">{{ $post['title'] }}</a></h3>
        @if ($post['short_content'])<p class="mt-2 line-clamp-3 text-muted">{{ $post['short_content'] }}</p>@endif
    </div>
</article>
