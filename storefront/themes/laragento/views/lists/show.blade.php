@extends('account.frame')
@section('title', $list->name)
@section('account')
<p class="mb-5"><a class="link" href="{{ route('lists') }}">← {{ __('My Shopping Lists') }}</a></p>
@if ($items)
<form method="post" action="{{ route('lists.update', $list->id) }}">@csrf @method('put')
    <table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Item') }}</th><th class="text-right">{{ __('Price') }}</th><th class="px-3 text-center">{{ __('Qty') }}</th><th></th></tr>
    @foreach ($items as $item)<tr class="border-b border-line align-top"><td class="flex gap-4 py-4"><span class="photo hidden w-20 shrink-0 rounded-xl sm:block"><x-picture :url="$item['image']" :widths="[160, 240]" sizes="80px" alt="" width="80" height="100" class="aspect-[4/5] w-full object-contain" /></span>
            <div><a href="/{{ $item['url'] }}" class="font-semibold">{{ $item['name'] }}</a>@if ($item['labels'])<div class="text-sm text-muted">{{ implode(', ', $item['labels']) }}</div>@endif @if (! $item['in_stock'])<div class="text-sm text-accent">{{ __('Out of stock') }}</div>@endif</div></td>
        <td class="py-4 text-right"><x-price :product="$item" /></td><td class="px-3 py-3 text-center"><input class="field w-20 text-center" type="number" min="0" step="any" name="items[{{ $item['item'] }}]" value="{{ $item['qty'] }}" aria-label="{{ __('Qty') }} {{ $item['name'] }}"></td>
        <td class="py-3 text-right"><button class="text-xl text-muted" name="items[{{ $item['item'] }}]" value="0" aria-label="{{ __('Remove :name', ['name' => $item['name']]) }}">&times;</button></td></tr>@endforeach</table>
    <div class="mt-4 flex flex-wrap justify-end gap-3"><button class="button-2">{{ __('Save') }}</button><button class="button" form="buy">{{ __('All to the cart') }}</button></div></form>
<form method="post" action="{{ route('lists.buy', $list->id) }}" id="buy">@csrf</form>
@else<p>{{ __('There is nothing in this list yet.') }}</p>@endif
<div class="mt-10 flex flex-wrap items-end gap-x-6 gap-y-3"><form method="post" action="{{ route('lists.update', $list->id) }}" class="flex max-w-md grow items-end gap-3">@csrf @method('put')<label class="grow">{{ __('Name of the list') }}<input class="field" name="name" value="{{ $list->name }}" maxlength="255" required></label><button class="button-2">{{ __('Rename') }}</button></form>
    <form method="post" action="{{ route('lists.remove', $list->id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove the list?') }}">@csrf @method('delete')<button class="link">{{ __('Remove the list') }}</button></form></div>
@endsection
