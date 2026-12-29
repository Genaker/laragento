@extends('layout')
@section('title', __('Quick Order'))
@section('content')
<h1 class="mb-2 title">{{ __('Quick Order') }}</h1>
<p class="mb-5 text-muted">{{ __('Write a SKU and a quantity in every line, or copy both columns from Excel.') }}</p>
<form method="post" action="{{ route('quick-order.add') }}" enctype="multipart/form-data" class="max-w-xl space-y-4">@csrf
    <label class="block">{{ __('SKU and quantity') }}<textarea class="field font-mono" name="lines" rows="10" spellcheck="false" placeholder="24-MB01, 5&#10;MH01-M-Black, 2">{{ old('lines') }}</textarea></label>
    <label class="block">{{ __('Or a CSV file') }}<input class="field" type="file" name="file" accept=".csv,.txt"></label>
    <button class="button">{{ __('Add to Cart') }}</button></form>
@endsection
