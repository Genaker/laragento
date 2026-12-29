@extends('account.frame')
@section('title', __('Order # :number', ['number' => $order['number']]))
@php($inside = Laragento\Modules\Taxes::isInside(app(App\Shop::class)->store()) ? '_with_tax' : '')
@php($sum = fn ($value) => app(App\Shop::class)->sum($value, $order['currency']))
@section('account')
<p class="mb-4"><b class="uppercase">{{ __($order['status']) }}</b> {{ $order['date'] }}</p>
<form method="post" action="{{ route('again', $order['number']) }}" class="mb-6">@csrf<button class="button-2">{{ __('Reorder') }}</button></form>
<table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Product Name') }}</th><th>SKU</th><th class="text-right">{{ __('Price') }}</th><th class="text-right">{{ __('Qty') }}</th><th class="text-right">{{ __('Subtotal') }}</th></tr>
@foreach ($order['items'] as $item)<tr class="border-b border-line"><td class="py-2">{{ $item['name'] }}@foreach ($item['choice'] as $label => $value)<div class="text-sm text-muted">{{ $label }}: {{ $value }}</div>@endforeach</td><td>{{ $item['sku'] }}</td><td class="text-right">{{ $sum($item["price{$inside}"]) }}</td><td class="text-right">{{ $item['qty'] }}</td><td class="text-right">{{ $sum($item["total{$inside}"]) }}</td></tr>@endforeach
@foreach (\App\Shop::sumsOf($order) as $field => $label)@if ((float) $order[$field] || in_array($field, ['subtotal', 'subtotal_with_tax', 'grand_total'], true))<tr @class(['text-right', 'font-bold' => $field === 'grand_total'])><td colspan="4" class="py-1">{{ $label }}</td><td>{{ $sum($order[$field]) }}</td></tr>@endif @endforeach</table>
<div class="mt-6 grid gap-6 md:grid-cols-3">@if ($order['shipping_address'])<div><h2 class="mb-1 font-semibold">{{ __('Shipping Address') }}</h2><x-lines :address="$order['shipping_address']" /></div><div><h2 class="mb-1 font-semibold">{{ __('Shipping Method') }}</h2>{{ $order['shipping_method'] }}</div>@endif<div><h2 class="mb-1 font-semibold">{{ __('Billing address') }}</h2><x-lines :address="$order['billing_address']" /></div></div>
@endsection
