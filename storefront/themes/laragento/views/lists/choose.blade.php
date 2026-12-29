@extends('account.frame')
@section('title', __('Which list?'))
@section('account')
@foreach ($lists as $list)<form method="post" action="{{ route('lists.choose') }}" class="border-b border-line">@csrf<button class="flex w-full justify-between py-4 text-left font-semibold hover:underline" name="list" value="{{ $list->id }}"><span>{{ $list->name }}</span><span class="font-normal text-muted">{{ $list->items }}</span></button></form>@endforeach
<form method="post" action="{{ route('lists.choose') }}" class="mt-8 flex max-w-md items-end gap-3">@csrf<label class="grow">{{ __('A new list') }}<input class="field" name="name" maxlength="255" placeholder="{{ __('Name of the list') }}" required></label><button class="button">{{ __('Add') }}</button></form>
@endsection
