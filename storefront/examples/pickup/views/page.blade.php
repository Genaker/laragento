@extends('layout')
@section('title', __('Pick up in the shop'))
@section('content')
    <h1 class="title mb-6">{{ __('Pick up in the shop') }}</h1>
    <p>{{ config('pickup.address') }}</p>
@endsection
