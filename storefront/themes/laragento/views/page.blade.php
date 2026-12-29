@extends('layout')
@section('title', (string) $page['meta_title'])
@section('description', (string) $page['meta_description'])
@section('crumbs')<span>/</span> <b>{{ $page['title'] }}</b>@endsection
@section('content')
    <h1 class="mb-6 title">{{ $page['heading'] ?: $page['title'] }}</h1>
    <x-content :parts="$page['parts']" first />
@endsection
