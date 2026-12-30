@extends('account.frame')
@section('title', __('My Price Requests'))
@section('account')
@forelse ($quotes as $quote)
<div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-line py-4"><a class="font-semibold" href="{{ route('quotes.show', $quote->id) }}">{{ __('Price request') }} {{ $quote->id }}</a><span class="text-muted">{{ $format->time($quote->created_at) }}</span><span>{{ app(Laragento\B2B\Admin\QuoteRequestGrid::class)->states()[$quote->state] }}@if ($quote->valid_until), {{ __('Works until') }} {{ $quote->valid_until }}@endif</span></div>
@empty<p>{{ __('You have not asked for a price yet. Put products into the cart and press "Ask for a better price" there.') }}</p>@endforelse
@endsection
