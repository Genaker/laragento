@extends('account.frame')
@section('title', __('My Shopping Lists'))
@section('account')
@forelse ($lists as $list)
<div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-line py-4"><a class="font-semibold" href="{{ route('lists.show', $list->id) }}">{{ $list->name }}</a>
    <div class="flex items-center gap-5"><span class="text-muted">{{ __('Products') }}: {{ $list->items }}</span>@if ($list->items)<form method="post" action="{{ route('lists.buy', $list->id) }}">@csrf<button class="button-2">{{ __('All to the cart') }}</button></form>@endif</div></div>
@empty<p>{{ __('You have no lists yet. Make one here, on the page of a product or from your cart.') }}</p>@endforelse
@if (count($shared))<h2 class="mt-8 text-lg font-semibold">{{ __('Lists of colleagues') }}</h2>@foreach ($shared as $list)
<div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-line py-4"><span><a class="font-semibold" href="{{ route('lists.show', $list->id) }}">{{ $list->name }}</a> <span class="text-muted">{{ $list->owner }}</span></span>
    <div class="flex items-center gap-5"><span class="text-muted">{{ __('Products') }}: {{ $list->items }}</span>@if ($list->items)<form method="post" action="{{ route('lists.buy', $list->id) }}">@csrf<button class="button-2">{{ __('All to the cart') }}</button></form>@endif</div></div>@endforeach @endif
<form method="post" action="{{ route('lists.create') }}" class="mt-8 flex max-w-md items-end gap-3">@csrf<label class="grow">{{ __('Name of the list') }}<input class="field" name="name" value="{{ old('name') }}" maxlength="255" required></label><button class="button">{{ __('Create') }}</button></form>
@endsection
