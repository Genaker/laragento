@extends('layout')
@inject('blog', 'Laragento\Blog\Blog')
@section('title', $title.($page > 1 ? ' - '.__('Page').' '.$page : ''))
@section('description', $description)
@section('crumbs')<span>/</span> @if ($path)<a href="{{ $blog->address() }}">{{ __(config('blog.title')) }}</a> <span>/</span> @endif<b>{{ $heading }}</b>@endsection
@push('head')
    @if (config('blog.feed'))<link rel="alternate" type="application/rss+xml" title="{{ __(config('blog.title')) }}" href="{{ $blog->address('feed') }}">@endif
    @if ($search !== '')<meta name="robots" content="noindex,follow">@endif
@endpush
@section('content')
    <h1 class="mb-8 title">{{ $heading }}</h1>
    <div class="grid gap-12 lg:grid-cols-[1fr_18rem]">
        <div>
            @if ($search !== '')<p class="mb-6 text-muted">{{ __('Found for ":text": :count', ['text' => $search, 'count' => $total]) }}</p>@endif
            <div class="space-y-10">@forelse ($posts as $post)@include('blog.teaser')@empty<p class="text-muted">{{ __('There are no posts yet') }}</p>@endforelse</div>
            @if ($pages > 1)<nav class="mt-10 flex items-center justify-between gap-4" aria-label="{{ __('Pages') }}">
                @if ($page > 1)<a class="button-2" rel="prev" href="{{ $blog->address($path, $query + ($page > 2 ? ['p' => $page - 1] : [])) }}">← {{ __('Previous') }}</a>@else<span></span>@endif
                <span class="text-sm text-muted">{{ $page }} / {{ $pages }}</span>
                @if ($page < $pages)<a class="button-2" rel="next" href="{{ $blog->address($path, $query + ['p' => $page + 1]) }}">{{ __('Next') }} →</a>@else<span></span>@endif
            </nav>@endif
        </div>
        @include('blog.sidebar')
    </div>
@endsection
