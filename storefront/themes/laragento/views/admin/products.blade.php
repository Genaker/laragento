@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Products') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }} <x-badge :tone="$tone">{{ $product['status'] }}</x-badge></h1>
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="space-y-4 rounded-2xl bg-white p-6"><div class="flex flex-wrap gap-2">@foreach ($pictures as $picture)<img src="{{ $picture }}" alt="" width="96" height="120" loading="lazy" class="h-[120px] w-24 rounded-lg object-contain">@endforeach</div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">@foreach (['ID' => 'entity_id', 'SKU' => 'sku', __('Type') => 'type_id', __('Price') => 'price', __('Qty') => 'qty', __('Visibility') => 'visibility'] as $label => $field)@if ($product[$field] !== '')<dt class="text-muted">{{ $label }}</dt><dd>{{ $product[$field] }}</dd>@endif @endforeach
        @foreach ($sources as $source)<dt class="text-muted">{{ $source['name'] }}</dt><dd>{{ $source['qty'] }}</dd>@endforeach
        @if ($categories)<dt class="text-muted">{{ __('Categories') }}</dt><dd>{{ implode(', ', $categories) }}</dd>@endif</dl></section>
    <section class="rounded-2xl bg-white p-6 lg:col-span-2"><h2 class="mb-3 font-semibold">{{ __('Attributes') }}</h2>
        <dl class="grid grid-cols-[minmax(8rem,14rem)_1fr] gap-x-6 gap-y-2">@foreach ($attributes as $one)<dt class="text-muted">{{ $one['label'] }}</dt><dd class="min-w-0 break-words">{{ Str::limit(html_entity_decode(strip_tags($one['value'])), 1000) }}</dd>@endforeach</dl></section>
    @if (app(App\Enterprise\CustomerPrices::class)->isOn() && app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))@include('admin.prices', ['productId' => $product['entity_id']])@endif
</div>
@endsection
