@extends('layout')
@inject('blog', 'Laragento\Blog\Blog')
@section('title', $post['meta_title'] ?: $post['title'])
@section('description', (string) ($post['meta_description'] ?: $post['short_content']))
@section('crumbs')<span>/</span> <a href="{{ $blog->address() }}">{{ __(config('blog.title')) }}</a> <span>/</span> <b>{{ $post['title'] }}</b>@endsection
@push('head')
    @include('blog.styles')
    <meta property="og:type" content="article"><meta property="og:title" content="{{ $post['title'] }}">@if ($picture = $blog->image($post['image']))<meta property="og:image" content="{{ url($picture) }}">@endif
    <script type="application/ld+json">{!! json_encode(array_filter(['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => $post['title'], 'datePublished' => str_replace(' ', 'T', $post['published_at']).'Z',
        'dateModified' => str_replace(' ', 'T', $post['updated_at']).'Z', 'author' => $post['author'] ? ['@type' => 'Person', 'name' => $post['author']] : null, 'image' => $picture ? url($picture) : null,
        'mainEntityOfPage' => $blog->address($post['url_key'])]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endpush
@section('content')
    <div class="grid gap-12 lg:grid-cols-[1fr_18rem]">
        <article class="blog-post mx-auto w-full max-w-3xl">
            <p class="mb-3 flex flex-wrap gap-2 text-sm">@foreach ($post['categories'] as $one)<a class="rounded-full bg-soft px-3 py-1 font-medium hover:underline" href="{{ $blog->address("category/{$one['url_key']}") }}">{{ $one['name'] }}</a>@endforeach</p>
            <h1 class="title">{{ $post['title'] }}</h1>
            <p class="mb-6 mt-3 text-sm text-muted"><time datetime="{{ substr($post['published_at'], 0, 10) }}">{{ $blog->day($post['published_at']) }}</time>@if ($post['author']) · {{ $post['author'] }}@endif @if (config('blog.words_in_minute')) · {{ __(':count min read', ['count' => $minutes]) }}@endif</p>
            @if ($post['short_content'])<p class="mb-8 text-lg text-muted md:text-xl">{{ $post['short_content'] }}</p>@endif
            @if ($picture)<img class="mb-10 aspect-[16/9] w-full rounded-2xl object-cover" src="{{ $picture }}" alt="" fetchpriority="high">@endif
            @if (config('blog.contents') && count($contents) >= config('blog.contents'))<nav class="mb-10 rounded-2xl border border-line p-6" aria-label="{{ __('In this post') }}"><h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-muted">{{ __('In this post') }}</h2>
                <ol class="space-y-2">@foreach ($contents as $one)<li @class(['pl-5' => $one['level'] === 3])><a class="font-medium hover:underline" href="#{{ $one['id'] }}">{{ $one['text'] }}</a></li>@endforeach</ol></nav>@endif
            @foreach ($parts as $part)
                @if ($part['type'] === 'html')<div class="prose">{!! app(App\Pictures::class)->html($part['html'], ! $picture && $loop->first) !!}</div>
                @else<section class="blog-products" aria-label="{{ __('Products of this post') }}"><h2>{{ __('Shop the post') }}</h2>
                    <ul @class(['grid grid-cols-2 gap-x-4 gap-y-8 md:gap-x-6', 'md:grid-cols-3' => count($part['items']) > 2]) x-data="swatches">@foreach ($part['items'] as $item)<x-card :item="$item" />@endforeach</ul></section>
                @endif
            @endforeach
            @if ($post['tags'])<ul class="mt-10 flex flex-wrap gap-2" aria-label="{{ __('Tags') }}">@foreach ($post['tags'] as $one)<li><a class="rounded-full border border-line px-3 py-1 text-sm hover:border-ink" href="{{ $blog->address("tag/{$one['url_key']}") }}">#{{ $one['name'] }}</a></li>@endforeach</ul>@endif
            @include('blog.share')
            @if ($products)<section class="blog-products mt-12" aria-label="{{ __('Products of this post') }}"><h2>{{ __('Products of this post') }}</h2>
                <ul @class(['grid grid-cols-2 gap-x-4 gap-y-8 md:gap-x-6', 'md:grid-cols-3' => count($products) > 2]) x-data="swatches">@foreach ($products as $item)<x-card :item="$item" />@endforeach</ul></section>@endif
            @if ($neighbours['older'] || $neighbours['newer'])<nav class="mt-12 grid gap-4 border-t border-line pt-8 sm:grid-cols-2" aria-label="{{ __('Other posts') }}">
                @if ($one = $neighbours['older'])<a class="group" rel="prev" href="{{ $blog->address($one['url_key']) }}"><span class="text-sm text-muted">← {{ __('Previous post') }}</span><span class="mt-1 block font-semibold group-hover:underline">{{ $one['title'] }}</span></a>@else<span></span>@endif
                @if ($one = $neighbours['newer'])<a class="group sm:text-right" rel="next" href="{{ $blog->address($one['url_key']) }}"><span class="text-sm text-muted">{{ __('Next post') }} →</span><span class="mt-1 block font-semibold group-hover:underline">{{ $one['title'] }}</span></a>@endif
            </nav>@endif
            @if ($related)<section class="mt-14"><h2 class="mb-6 text-2xl font-bold">{{ __('Read also') }}</h2><div class="grid gap-6 sm:grid-cols-2">@foreach (array_slice($related, 0, 2) as $post)@include('blog.card')@endforeach</div></section>@endif
        </article>
        @include('blog.sidebar')
    </div>
@endsection
