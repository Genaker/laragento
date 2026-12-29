@extends('admin.layout')
@section('title', $grid->title())
@push('head')
    <link rel="stylesheet" href="/admin-files/gridjs.css">
    <script defer src="/admin-files/gridjs.js"></script><script defer src="/admin-files/grid.js"></script>
@endpush
@php($fields = $grid->fields())
@php($config = [
    'dataUrl' => route('admin.data', $name), 'rowUrl' => route('admin.show', [$name, 0]), 'pageSize' => $grid::SIZES[0],
    'columns' => array_values(array_map(fn ($key, $field) => ['id' => $key, 'name' => $field['label'], 'hidden' => $field['hidden'], 'sortable' => $field['sortable'], 'tones' => (object) $grid->tonesOf($key), 'isPicture' => $field['type'] === 'picture', 'isNumber' => in_array($field['type'], ['number', 'price'], true)], array_keys($fields), $fields)),
    'text' => ['any' => __('Any'), 'loading' => __('Loading...'), 'nothing' => __('Nothing is found'), 'error' => __('The data did not come. Reload the page'), 'previous' => __('Previous'), 'next' => __('Next'),
        'showing' => __('Showing'), 'to' => __('to'), 'of' => __('of'), 'records' => __('records'), 'moreThan' => __('more than')],
])
@section('content')
@includeIf("admin.new.{$name}")
<div class="rounded-2xl bg-white p-5 md:p-6" id="grid" data-config="{{ json_encode($config) }}">
    <h1 class="mb-5 text-2xl font-bold">{{ $grid->title() }}</h1>
    <form class="mb-5 grid grid-cols-2 items-end gap-3 md:grid-cols-4 xl:grid-cols-8" data-role="filters">
        @foreach ($fields as $key => $field)@if ($field['filter'])
        <div class="text-sm">
            @if ($field['element'] === 'select')
            <label>{{ $field['label'] }}<select class="field" name="filter[{{ $key }}]"><option value="">{{ __('Any') }}</option>@foreach ($field['options'] as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
            @elseif ($field['element'] === 'multiselect')
            <span id="label-{{ $key }}">{{ $field['label'] }}</span>
            <details class="relative" data-role="list"><summary class="field truncate" aria-labelledby="label-{{ $key }}" data-role="chosen">{{ __('Any') }}</summary>
                <div class="absolute z-10 max-h-72 w-full min-w-48 space-y-1 overflow-auto rounded-lg border border-line bg-white p-3 shadow-xl">@foreach ($field['options'] as $value => $label)<label class="flex gap-2"><input type="checkbox" name="filter[{{ $key }}][]" value="{{ $value }}"><span>{{ $label }}</span></label>@endforeach</div></details>
            @else
            <label>{{ $field['label'] }}<input class="field" name="filter[{{ $key }}]" autocomplete="off" @if ($field['type'] !== 'text') placeholder="{{ $field['type'] === 'datetime' ? '2026-12' : '10..20' }}" @endif></label>
            @endif
        </div>
        @endif @endforeach
        <div class="col-span-2 flex gap-2"><button class="button px-5 py-2.5">{{ __('Filter') }}</button><button type="button" class="button-2" data-role="clear">{{ __('Clear') }}</button></div>
    </form>
    <p class="note note-bad" data-role="message" role="alert" hidden></p>
    <div data-role="table"></div>
    <label class="mt-4 inline-flex items-center gap-2 text-sm text-muted">{{ __('Show per page:') }} <select class="field w-auto py-1.5" data-role="page-size">@foreach ($grid::SIZES as $size)<option>{{ $size }}</option>@endforeach</select></label>
</div>
@endsection
