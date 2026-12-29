@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Customer prices') }}</a></p>
<h1 class="mb-5 text-2xl font-bold"><a class="link" href="{{ route('admin.show', [$price->owner === 'company' ? 'companies' : 'customers', $price->owner_id]) }}">{{ $price->name }}</a></h1>
@include('b2b.websites')
@include('b2b.prices', ['owner' => $price->owner, 'ownerId' => $price->owner_id])
@endsection
