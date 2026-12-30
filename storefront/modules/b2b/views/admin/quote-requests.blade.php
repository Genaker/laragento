@extends('admin.layout')
@section('title', $title)
@section('content')
@php($money = fn ($sum) => $format->money($sum))
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Price requests') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }} <x-badge :tone="Laragento\B2B\Admin\QuoteRequestGrid::TONES[$quote->state]">{{ app(Laragento\B2B\Admin\QuoteRequestGrid::class)->states()[$quote->state] }}</x-badge></h1>
<div class="space-y-5"><section class="rounded-2xl bg-white p-6">
    @if ($customer)<p><a class="link" href="{{ route('admin.show', ['customers', $customer->entity_id]) }}">{{ $customer->firstname }} {{ $customer->lastname }}</a>, {{ $customer->email }}</p>@endif
    <p class="text-sm text-muted">{{ $format->time($quote->created_at) }}</p>
    @if ($quote->message)<p class="mt-3 whitespace-pre-line break-words">{{ $quote->message }}</p>@endif
    @if ($quote->answer)<p class="mt-3 whitespace-pre-line break-words"><b>{{ __('Answer') }}:</b> {{ $quote->answer }}</p>@endif
    @if ($quote->valid_until)<p class="mt-3">{{ __('Works until') }}: <b>{{ $quote->valid_until }}</b>, {{ $quote->author }}</p>@endif</section>
<form method="post" action="{{ route('admin.quotes.answer', $quote->id) }}" class="overflow-x-auto rounded-2xl bg-white p-6">@csrf
    <table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Product') }}</th><th class="text-right">{{ __('Qty') }}</th><th class="text-right">{{ __('Usual price') }}</th><th class="text-right">{{ __('Our offer') }}</th></tr>
    @foreach ($items as $item)<tr class="border-b border-line"><td class="py-2"><a class="link" href="{{ route('admin.show', ['products', $item->product_id]) }}">{{ $item->name }}</a> <span class="text-sm text-muted">{{ $item->sku }}</span></td><td class="text-right">{{ (float) $item->qty }}</td><td class="text-right">{{ $money($item->usual) }}</td>
        <td class="py-1 text-right">@if ($quote->state === 'waiting')<input class="field ml-auto w-32 text-right" type="number" step="0.01" min="0" name="prices[{{ $item->id }}]" value="{{ old("prices.{$item->id}") }}" aria-label="{{ __('Our offer') }}">@elseif ($item->price !== null)<b>{{ $money($item->price) }}</b>@endif</td></tr>@endforeach</table>
    @if ($quote->state === 'waiting')<div class="mt-5 grid gap-4 md:grid-cols-3"><label>{{ __('Works until') }}<input class="field" type="date" name="until" value="{{ old('until', now()->addDays(14)->toDateString()) }}" required></label>
        <label class="md:col-span-2">{{ __('Answer for the customer') }}<textarea class="field" name="answer" rows="2" maxlength="5000">{{ old('answer') }}</textarea></label></div>
    <p class="my-4 text-sm text-muted">{{ __('The offer becomes a price of this customer: from this quantity, until this day. An empty field leaves the usual price.') }}</p>
    <div class="flex gap-3"><button class="button">{{ __('Send the offer') }}</button><button class="button-2" formaction="{{ route('admin.quotes.reject', $quote->id) }}" formnovalidate>{{ __('Reject') }}</button></div>@endif</form></div>
@endsection
