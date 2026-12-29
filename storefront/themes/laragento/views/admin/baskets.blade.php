@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Baskets') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
@include('b2b.websites')
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="space-y-4 rounded-2xl bg-white p-6"><form method="post" action="{{ route('admin.baskets.rename', $basket->id) }}" class="flex items-end gap-2">@csrf @method('put')<label class="grow">{{ __('Name') }}<input class="field" name="name" maxlength="255" value="{{ $basket->name }}" required></label><button class="button-2">{{ __('Save') }}</button></form>
        <form method="post" action="{{ route('admin.baskets.remove', $basket->id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove the basket and its prices?') }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form></section>
    @foreach (['categories' => __('Categories'), 'products' => __('Products')] as $kind => $label)
    <section class="rounded-2xl bg-white p-6"><h2 class="mb-2 font-semibold">{{ $label }}: {{ count($$kind) }}</h2>
        <ul class="mb-4 flex max-h-72 flex-wrap gap-2 overflow-y-auto">@foreach ($kind === 'products' ? $products->pluck('sku', 'entity_id') : $categories as $one => $text)<li><form method="post" action="{{ route('admin.baskets.out', [$basket->id, $kind, $one]) }}" class="chip bg-line">@csrf @method('delete')@if ($kind === 'products')<a href="{{ route('admin.show', ['products', $one]) }}">{{ $text }}</a>@else{{ $text }}@endif <button aria-label="{{ __('Remove') }}">&times;</button></form></li>@endforeach</ul>
        <form method="post" action="{{ route('admin.baskets.add', $basket->id) }}" class="space-y-3">@csrf
            @if ($kind === 'products')<label class="block">{{ __('SKUs, in lines or with commas') }}<textarea class="field" name="skus" rows="3" required>{{ old('skus') }}</textarea></label>
            @else<label class="block">{{ __('With subcategories, and with what is added to them later') }}<select class="field" name="categories[]" multiple size="8" required>@foreach (array_diff_key($allCategories, $categories) as $one => $text)<option value="{{ $one }}">{{ $text }}</option>@endforeach</select></label>@endif
            <button class="button">{{ __('Add') }}</button></form></section>
    @endforeach
    @include('b2b.prices', ['scope' => 'basket', 'target' => $basket->id])
</div>
@endsection
