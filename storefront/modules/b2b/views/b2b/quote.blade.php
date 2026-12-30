@extends('account.frame')
@section('title', __('Price request').' '.$quote->id)
@inject('shop', 'App\Shop')
@section('account')
<p class="mb-4"><a class="link" href="{{ route('quotes') }}">← {{ __('My Price Requests') }}</a></p>
<p class="mb-4">{{ __('Status') }}: <b>{{ app(Laragento\B2B\Admin\QuoteRequestGrid::class)->states()[$quote->state] }}</b>@if ($quote->valid_until). {{ __('Works until') }}: <b>{{ $quote->valid_until }}</b>@endif</p>
@if ($quote->message)<p class="mb-4 whitespace-pre-line break-words text-muted">{{ $quote->message }}</p>@endif
@if ($quote->answer)<p class="note mb-4 whitespace-pre-line break-words">{{ $quote->answer }}</p>@endif
<div class="overflow-x-auto"><table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Item') }}</th><th class="text-right">{{ __('Qty') }}</th><th class="text-right">{{ __('Usual price') }}</th><th class="text-right">{{ __('Our offer') }}</th></tr>
@foreach ($items as $item)<tr class="border-b border-line"><td class="py-3">{{ $item->name }}<div class="text-sm text-muted">{{ $item->sku }}</div></td><td class="text-right">{{ (float) $item->qty }}</td><td class="text-right">{{ $shop->money($item->usual) }}</td><td class="text-right">@if ($item->price !== null)<b>{{ $shop->money($item->price) }}</b>@else—@endif</td></tr>@endforeach</table></div>
@if ($isOpen)<form method="post" action="{{ route('quotes.buy', $quote->id) }}" class="mt-5">@csrf<button class="button">{{ __('All to the cart') }}</button></form><p class="mt-3 text-sm text-muted">{{ __('The price works from the quantity you asked for.') }}</p>@endif
@endsection
