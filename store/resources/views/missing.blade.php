@extends('layout')
@section('title', $page['meta_title'] ?? __('Page not found'))
@section('content')
    <h1 class="mb-6 title">{{ ($page['heading'] ?? null) ?: $page['title'] ?? __('Page not found') }}</h1>
    @if ($page)<x-content :parts="$page['parts']" />@else<p><a class="button" href="{{ route('home') }}">{{ __('Home') }}</a></p>@endif
@endsection
