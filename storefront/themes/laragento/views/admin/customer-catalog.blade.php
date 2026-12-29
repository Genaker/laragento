@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Customer catalog') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
@include('b2b.websites')
@include('b2b.catalog', ['owner' => $rule->owner, 'ownerId' => $rule->owner_id])
@endsection
