@extends('admin.layout')
@section('title', $title)
@php($text = App\Admin\Grid::text(...))
@php($sum = fn ($value) => App\Admin\Grid::money((float) $value, $invoice['currency']))
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Invoices') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }} <x-badge :tone="['paid' => 'good', 'canceled' => 'bad'][$invoice['state']] ?? 'wait'">{{ __(ucfirst((string) $invoice['state'])) }}</x-badge></h1>
<section class="overflow-x-auto rounded-2xl bg-white p-6"><p class="mb-4">{{ $invoice['date'] }} · <a class="link" href="{{ route('admin.show', ['orders', $order]) }}">{{ __('Order # :number', ['number' => $invoice['order']]) }}</a></p>
    <table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Product Name') }}</th><th>SKU</th><th class="text-right">{{ __('Price') }}</th><th class="text-right">{{ __('Qty') }}</th><th class="text-right">{{ __('Subtotal') }}</th></tr>
    @foreach ($invoice['items'] as $item)<tr class="border-b border-line"><td class="py-2">{{ $text($item['name']) }}</td><td>{{ $item['sku'] }}</td><td class="text-right">{{ $sum($item['price']) }}</td><td class="text-right">{{ $item['qty'] }}</td><td class="text-right">{{ $sum($item['total']) }}</td></tr>@endforeach
    @foreach (['subtotal' => __('Subtotal'), 'discount' => __('Discount'), 'shipping' => __('Shipping'), 'tax' => __('Tax'), 'grand_total' => __('Total')] as $field => $label)@if ($invoice[$field] || $field === 'grand_total')<tr @class(['text-right', 'font-bold' => $field === 'grand_total'])><td colspan="4" class="py-1">{{ $label }}</td><td>{{ $sum($invoice[$field]) }}</td></tr>@endif @endforeach</table></section>
@endsection
