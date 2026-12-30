@extends('layout')
@inject('blog', 'Laragento\Blog\Blog')
@section('title', $post['meta_title'] ?: $post['title'])
@section('description', (string) ($post['meta_description'] ?: $post['short_content']))
@section('crumbs')<span>/</span> <a href="{{ $blog->address() }}">{{ __(config('blog.title')) }}</a> <span>/</span> <b>{{ $post['title'] }}</b>@endsection
@push('head')
    <meta property="og:type" content="article"><meta property="og:title" content="{{ $post['title'] }}">@if ($picture = $blog->image($post['image']))<meta property="og:image" content="{{ url($picture) }}">@endif
    <script type="application/ld+json">{!! json_encode(array_filter(['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => $post['title'], 'datePublished' => str_replace(' ', 'T', $post['published_at']).'Z',
        'dateModified' => str_replace(' ', 'T', $post['updated_at']).'Z', 'author' => $post['author'] ? ['@type' => 'Person', 'name' => $post['author']] : null, 'image' => $picture ? url($picture) : null,
        'mainEntityOfPage' => $blog->address($post['url_key'])]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endpush
@section('content')
    <div class="grid gap-12 lg:grid-cols-[1fr_18rem]">
        <article>
            <h1 class="title">{{ $post['title'] }}</h1>
            <p class="mb-6 mt-2 text-sm text-muted"><time datetime="{{ substr($post['published_at'], 0, 10) }}">{{ $blog->day($post['published_at']) }}</time>@if ($post['author']) · {{ $post['author'] }}@endif
                @foreach ($post['categories'] as $one) · <a class="hover:underline" href="{{ $blog->address("category/{$one['url_key']}") }}">{{ $one['name'] }}</a>@endforeach</p>
            @if ($picture)<img class="mb-8 max-h-[30rem] w-full rounded-2xl object-cover" src="{{ $picture }}" alt="" fetchpriority="high">@endif
            <div class="prose">{!! app(App\Pictures::class)->html((string) $post['content'], ! $picture) !!}</div>
            @if ($post['tags'])<ul class="mt-8 flex flex-wrap gap-2" aria-label="{{ __('Tags') }}">@foreach ($post['tags'] as $one)<li><a class="rounded-full border border-line px-3 py-1 text-sm hover:border-ink" href="{{ $blog->address("tag/{$one['url_key']}") }}">{{ $one['name'] }}</a></li>@endforeach</ul>@endif
            @if ($products)<h2 class="mb-6 mt-14 text-2xl font-bold">{{ __('Products of this post') }}</h2><ul class="grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 lg:grid-cols-3" x-data="swatches">@foreach ($products as $item)<x-card :item="$item" />@endforeach</ul>@endif
            @if ($related)<h2 class="mb-6 mt-14 text-2xl font-bold">{{ __('Read also') }}</h2><div class="space-y-8">@foreach ($related as $post)@include('blog.teaser', ['loop' => null])@endforeach</div>@endif
        </article>
        @include('blog.sidebar')
    </div>
@endsection
