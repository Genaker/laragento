@extends('layout')
@section('title', (string) $category['meta_title'])
@section('description', (string) $category['meta_description'])
@section('crumbs')@foreach ($category['parents'] as $parent) <span>/</span> <a href="/{{ $parent['url'] }}">{{ $parent['name'] }}</a>@endforeach <span>/</span> <b>{{ $category['name'] }}</b>@endsection
@section('content')
    <h1 class="title mb-5">{{ $category['name'] }}</h1>
    @if ($category['children'])<ul class="mb-8 flex flex-wrap gap-2">@foreach ($category['children'] as $child)<li><a class="button-2" href="/{{ $child['url'] }}">{{ $child['name'] }}</a></li>@endforeach</ul>
    @elseif ($side)<x-content :parts="$side" />@endif
    <x-content :parts="$top" />
@endsection
