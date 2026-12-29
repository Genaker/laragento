@extends('admin.layout')
@inject('panel', 'App\Admin\Panel')
@section('title', $title)
@php($text = App\Admin\Grid::text(...))
@php($sum = fn ($value) => App\Admin\Grid::money((float) $value, $order['currency']))
@php($time = App\Admin\Grid::time(...))
@php($grids = $panel->grids())
{{-- the same parts, and the same roles for them, as on the page of an order in Magento --}}
@php($parts = array_filter([
    'products' => __('Products'), 'invoices' => $order['invoices'] && $panel->isAllowed('Magento_Sales::sales_invoice') ? __('Invoices') : null,
    'shipments' => $order['shipments'] && $panel->isAllowed('Magento_Sales::shipment') ? __('Shipments') : null,
    'creditmemos' => $order['creditmemos'] && $panel->isAllowed('Magento_Sales::sales_creditmemo') ? __('Refunds') : null,
    'transactions' => $transactions && $panel->isAllowed('Magento_Sales::transactions_fetch') ? __('Transactions') : null,
    'history' => $order['history'] ? __('History') : null,
]))
@php($facts = [
            __('Date') => $time($about['created_at']), __('Status') => __($order['status']), __('Store') => str_replace("\n", ' / ', (string) $about['store_name']),
            __('Email') => $about['email_sent'] ? __('The order confirmation email was sent') : __('The order confirmation email is not sent'),
            __('Placed from IP') => $about['remote_ip'],
            __('Rate') => $about['base_currency_code'] === $about['order_currency_code'] ? null : '1 '.$about['base_currency_code'].' = '.(float) $about['base_to_order_rate'].' '.$about['order_currency_code'],
        ])
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Orders') }}</a></p>
<div class="mb-5 flex flex-wrap items-center gap-x-4 gap-y-2"><h1 class="text-2xl font-bold">{{ $title }}</h1><x-badge :tone="$tone">{{ __($order['status']) }}</x-badge>
    <nav class="flex flex-wrap gap-x-5 gap-y-1 text-sm md:ml-auto">@foreach ($parts as $part => $label)<a class="link" href="#{{ $part }}">{{ $label }}@if ($part !== 'products' && $part !== 'history') ({{ count($part === 'transactions' ? $transactions : $order[$part]) }})@endif</a>@endforeach</nav></div>
<div class="space-y-5">
    <div class="grid gap-5 md:grid-cols-2">
        <section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Order Information') }}</h2><x-facts :facts="$facts">@foreach (['parent' => __('Previous order'), 'child' => __('New order')] as $relation => $label)@if ($about["relation_{$relation}_id"])<dt class="text-muted">{{ $label }}</dt><dd><a class="link" href="{{ route('admin.show', ['orders', $about["relation_{$relation}_id"]]) }}">{{ $about["relation_{$relation}_real_id"] }}</a></dd>@endif @endforeach</x-facts></section>
        <section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Account Information') }}</h2><dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">
            <dt class="text-muted">{{ __('Customer') }}</dt><dd>@if ($order['customer'] && isset($grids['customers']))<a class="link" href="{{ route('admin.show', ['customers', $order['customer']]) }}">{{ $order['name'] }}</a>@else{{ $order['customer'] ? $order['name'] : __('Guest') }}@endif</dd>
            <dt class="text-muted">{{ __('Email') }}</dt><dd class="break-all"><a class="link" href="mailto:{{ $order['email'] }}">{{ $order['email'] }}</a></dd>
            <dt class="text-muted">{{ __('Group') }}</dt><dd>{{ $about['group'] }}</dd>
            @if ($about['customer_taxvat'])<dt class="text-muted">{{ __('Tax/VAT number') }}</dt><dd>{{ $about['customer_taxvat'] }}</dd>@endif
            @if ($about['customer_note'])<dt class="text-muted">{{ __('Comment') }}</dt><dd>{{ $about['customer_note'] }}</dd>@endif</dl></section>
        @if ($order['addresses']['billing'])<section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Billing address') }}</h2><x-lines :address="$order['addresses']['billing']" /></section>@endif
        @if ($order['addresses']['shipping'])<section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Shipping Address') }}</h2><x-lines :address="$order['addresses']['shipping']" /></section>@endif
        <section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Payment') }}</h2><x-facts :facts="[
            __('Method') => $order['payment']['title'] ?? '', __('Currency') => $order['currency'], __('Card') => $about['cc_last_4'] ? '•••• '.$about['cc_last_4'] : null,
            __('Purchase order') => $about['po_number'], __('Transaction') => $about['last_trans_id'],
        ]" /></section>
        @if ($order['shipping_method'])<section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Shipping') }}</h2><x-facts :facts="[__('Method') => $order['shipping_method'], __('Price') => $sum($order['shipping'])]" /></section>@endif
    </div>
    @include('admin.order-actions')
    @slots('admin.order')
    <section id="products" class="overflow-x-auto rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('Products') }}</h2>
        <table class="w-full min-w-[56rem]"><tr class="border-b border-line text-left">@foreach ([__('Product Name'), 'SKU', __('Status')] as $label)<th class="py-2 pr-4">{{ $label }}</th>@endforeach @foreach ([__('Price'), __('Qty'), __('Subtotal'), __('Tax'), __('Discount'), __('Total')] as $label)<th class="py-2 pl-4 text-right">{{ $label }}</th>@endforeach</tr>
        @foreach ($order['items'] as $item)<tr class="border-b border-line align-top"><td class="py-2 pr-4">@if ($item['product'] && isset($grids['products']))<a class="link" href="{{ route('admin.show', ['products', $item['product']]) }}">{{ $text($item['name']) }}</a>@else{{ $text($item['name']) }}@endif
                @foreach ($item['choice'] as $label => $value)<div class="text-sm text-muted">{{ $label }}: {{ $value }}</div>@endforeach
                @if ($item['type'] === 'bundle')@foreach ($item['inside'] as $one)<div class="text-sm text-muted">{{ $one['qty'] }} × {{ $text($one['name']) }}</div>@endforeach @endif</td>
            <td class="py-2 pr-4">{{ $item['sku'] }}</td><td class="py-2 pr-4"><x-badge :tone="$statuses[$item['id']][1]">{{ $statuses[$item['id']][0] }}</x-badge></td><td class="py-2 pl-4 text-right">{{ $sum($item['price']) }}</td>
            <td class="whitespace-nowrap py-2 pl-4 text-right">@foreach (['qty' => __('Ordered'), 'invoiced' => __('Invoiced'), 'shipped' => __('Shipped'), 'refunded' => __('Refunded'), 'canceled' => __('Canceled')] as $field => $label)@if ($item[$field])<div><span class="text-sm text-muted">{{ $label }}</span> {{ $item[$field] }}</div>@endif @endforeach</td>
            <td class="py-2 pl-4 text-right">{{ $sum($item['total']) }}</td><td class="py-2 pl-4 text-right">{{ $sum($item['tax']) }}</td><td class="py-2 pl-4 text-right">{{ $sum($item['discount']) }}</td><td class="py-2 pl-4 text-right">{{ $sum($item['total_with_tax'] - $item['discount']) }}</td></tr>@endforeach</table>
        <dl class="ml-auto mt-4 grid w-fit grid-cols-[auto_auto] gap-x-10 gap-y-1 text-right">
        @foreach (['subtotal' => __('Subtotal'), 'discount' => __('Discount').($order['coupon'] ? " ({$order['coupon']})" : ''), 'shipping' => __('Shipping'), 'tax' => __('Tax')] as $field => $label)@if ($order[$field] || $field === 'subtotal')<dt class="text-muted">{{ $label }}</dt><dd>{{ $sum($order[$field]) }}</dd>@endif @endforeach
            <dt class="font-bold">{{ __('Total') }}</dt><dd class="font-bold">{{ $sum($order['grand_total']) }}</dd>
            @if ($about['base_currency_code'] !== $about['order_currency_code'])<dt class="text-muted">{{ __('Total') }}, {{ $about['base_currency_code'] }}</dt><dd>{{ App\Admin\Grid::money((float) $about['base_grand_total'], $about['base_currency_code']) }}</dd>@endif
            <dt class="text-muted">{{ __('Total Paid') }}</dt><dd>{{ $sum($order['paid']) }}</dd><dt class="text-muted">{{ __('Total Refunded') }}</dt><dd>{{ $sum($order['refunded']) }}</dd>
            <dt class="font-bold">{{ __('Total Due') }}</dt><dd class="font-bold">{{ $sum($about['total_due']) }}</dd></dl></section>
    @foreach (['invoices' => __('Invoice #:number'), 'shipments' => __('Shipment #:number'), 'creditmemos' => __('Refund #:number')] as $part => $label)@isset($parts[$part])
    <section id="{{ $part }}" class="rounded-2xl bg-white p-6"><h2 class="font-semibold">{{ $parts[$part] }}</h2><ul class="divide-y divide-line">@foreach ($order[$part] as $document)
        <li class="py-3"><div class="flex flex-wrap gap-x-6 gap-y-1">@php($number = str_replace(':number', $document['number'], $label))@if ($part === 'invoices' && isset($grids['invoices'], $invoices[$document['number']]))<a class="link" href="{{ route('admin.show', ['invoices', $invoices[$document['number']]]) }}">{{ $number }}</a>@else<b>{{ $number }}</b>@endif<span class="text-muted">{{ $document['date'] }}</span>
                @isset($document['state'])<x-badge :tone="['paid' => 'good', 'refunded' => 'gray', 'open' => 'wait', 'pending' => 'wait'][$document['state']] ?? 'bad'">{{ __(ucfirst($document['state'])) }}</x-badge>@endisset @isset($document['grand_total'])<b class="ml-auto">{{ $sum($document['grand_total']) }}</b>@endisset</div>
            @foreach ($document['tracks'] ?? [] as $track)<p>{{ $track['title'] }}: <b>{{ $track['number'] }}</b></p>@endforeach
            <p class="text-sm text-muted">{{ implode(', ', array_map(fn ($item) => "{$item['qty']} × ".$text($item['name']), $document['items'])) }}</p></li>@endforeach</ul></section>@endisset @endforeach
    @isset($parts['transactions'])<section id="transactions" class="overflow-x-auto rounded-2xl bg-white p-6"><h2 class="mb-2 font-semibold">{{ $parts['transactions'] }}</h2><table class="w-full">
        <tr class="border-b border-line text-left">@foreach (['ID', __('Previous one'), __('Type'), __('Closed'), __('Date')] as $label)<th class="py-2 pr-4">{{ $label }}</th>@endforeach</tr>
        @foreach ($transactions as $one)<tr class="border-b border-line"><td class="break-all py-2 pr-4">{{ $one->txn_id }}</td><td class="break-all py-2 pr-4">{{ $one->parent_txn_id }}</td><td class="py-2 pr-4">{{ __(ucfirst((string) $one->txn_type)) }}</td><td class="py-2 pr-4">{{ $one->is_closed ? __('Yes') : __('No') }}</td><td class="whitespace-nowrap py-2">{{ $time($one->created_at) }}</td></tr>@endforeach</table></section>@endisset
    @isset($parts['history'])<section id="history" class="rounded-2xl bg-white p-6"><h2 class="mb-2 font-semibold">{{ $parts['history'] }}</h2><ul class="divide-y divide-line">@foreach (array_reverse($order['history']) as $one)<li class="py-3"><span class="text-muted">{{ $time($one['date']) }}</span> <b>{{ __((string) $one['status']) }}</b> <span class="text-sm text-muted">{{ $one['is_sent'] ? __('Customer notified') : __('Customer not notified') }}</span>@if ($one['comment'])<br>{{ html_entity_decode(strip_tags($one['comment'])) }}@endif</li>@endforeach</ul></section>@endisset
</div>
@endsection
