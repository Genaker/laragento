@extends('layout')
@section('title', $message)
@section('content')
    <p class="note mb-6">{{ $message }}</p>
    <p><a class="button" href="{{ route('home') }}">{{ __('Home') }}</a></p>
@endsection
