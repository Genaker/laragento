@extends('admin.layout')
@section('title', $title)
@php($sum = fn ($value) => App\Admin\Grid::money((float) $value, $order['currency']))
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Orders') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }} <span class="chip align-middle">{{ __($order['status']) }}</span></h1>
<div class="grid items-start gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">
    <section class="overflow-x-auto rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Products') }}</h2>
        <table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Product Name') }}</th><th>SKU</th><th class="text-right">{{ __('Price') }}</th><th class="text-right">{{ __('Qty') }}</th><th class="text-right">{{ __('Subtotal') }}</th></tr>
        @foreach ($order['items'] as $item)<tr class="border-b border-line align-top"><td class="py-2">@if ($item['product'])<a class="link" href="{{ route('admin.show', ['products', $item['product']]) }}">{{ $item['name'] }}</a>@else{{ $item['name'] }}@endif @foreach ($item['choice'] as $label => $value)<div class="text-sm text-muted">{{ $label }}: {{ $value }}</div>@endforeach</td><td class="py-2">{{ $item['sku'] }}</td><td class="py-2 text-right">{{ $sum($item['price']) }}</td>
            <td class="py-2 text-right">{{ $item['qty'] }}@foreach (['invoiced' => __('Invoiced'), 'shipped' => __('Shipped'), 'refunded' => __('Refunded'), 'canceled' => __('Canceled')] as $field => $label)@if ($item[$field])<div class="text-sm text-muted">{{ $label }}: {{ $item[$field] }}</div>@endif @endforeach</td><td class="py-2 text-right">{{ $sum($item['total']) }}</td></tr>@endforeach
        @foreach (['subtotal' => __('Subtotal'), 'discount' => __('Discount'), 'shipping' => __('Shipping'), 'tax' => __('Tax'), 'grand_total' => __('Total'), 'paid' => __('Paid'), 'refunded' => __('Refunded')] as $field => $label)@if ($order[$field] || $field === 'grand_total')<tr @class(['text-right', 'font-bold' => $field === 'grand_total'])><td colspan="4" class="py-1">{{ $label }}</td><td>{{ $sum($order[$field]) }}</td></tr>@endif @endforeach</table></section>
    @foreach (['invoices' => __('Invoice #:number'), 'shipments' => __('Shipment #:number'), 'creditmemos' => __('Refund #:number')] as $part => $label)@foreach ($order[$part] as $document)
    <section class="rounded-2xl bg-white p-6"><div class="flex justify-between gap-4"><h2 class="font-semibold">{{ str_replace(':number', $document['number'], $label) }}</h2><span class="text-muted">{{ $document['date'] }}</span></div>
        @foreach ($document['tracks'] ?? [] as $track)<p>{{ $track['title'] }}: <b>{{ $track['number'] }}</b></p>@endforeach
        <ul class="mt-2 text-sm text-muted">@foreach ($document['items'] as $item)<li>{{ $item['qty'] }} × {{ $item['name'] }}</li>@endforeach</ul>@isset($document['grand_total'])<p class="mt-2 font-semibold">{{ $sum($document['grand_total']) }}</p>@endisset</section>@endforeach @endforeach
    @if ($order['history'])<section class="rounded-2xl bg-white p-6"><h2 class="mb-2 font-semibold">{{ __('History') }}</h2><ul class="space-y-3">@foreach ($order['history'] as $one)<li><span class="text-sm text-muted">{{ App\Admin\Grid::time($one['date']) }}</span> <b>{{ __((string) $one['status']) }}</b><br>{{ strip_tags((string) $one['comment']) }}</li>@endforeach</ul></section>@endif
    </div>
    <section class="space-y-4 rounded-2xl bg-white p-6">
        <div><h2 class="mb-1 font-semibold">{{ __('Customer') }}</h2>@if ($order['customer'])<a class="link" href="{{ route('admin.show', ['customers', $order['customer']]) }}">{{ $order['name'] }}</a>@else{{ __('Guest') }}@endif<br>{{ $order['email'] }}</div>
        @if ($order['addresses']['shipping'])<div><h2 class="mb-1 font-semibold">{{ __('Shipping Address') }}</h2><x-lines :address="$order['addresses']['shipping']" /></div><div><h2 class="mb-1 font-semibold">{{ __('Shipping Method') }}</h2>{{ $order['shipping_method'] }}</div>@endif
        <div><h2 class="mb-1 font-semibold">{{ __('Billing address') }}</h2><x-lines :address="$order['addresses']['billing']" /></div>
        <div><h2 class="mb-1 font-semibold">{{ __('Payment') }}</h2>{{ $order['payment']['title'] ?? '' }}</div></section>
</div>
@endsection
