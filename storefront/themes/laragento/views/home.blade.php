@extends('layout')
@section('title', (string) $page['meta_title'])
@section('description', (string) ($page['meta_description'] ?: $page['title']))
@section('content')
    <h1 class="sr-only">{{ $page['heading'] ?: $page['title'] }}</h1>
    <x-content :parts="$page['parts']" first />
    @slots('home.bottom')
@endsection
