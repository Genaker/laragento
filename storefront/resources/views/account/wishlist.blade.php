@extends('account.frame')
@section('title', __('My Wish List'))
@section('account')
@if ($link)
<div class="panel mb-8" x-data="link(@js(__('My Wish List')))">
    <label for="link" class="font-semibold">{{ __('Everybody with this link sees your list') }}</label>
    <div class="mt-3 flex flex-wrap gap-2"><input class="field min-w-0 basis-60 grow" id="link" x-ref="link" value="{{ $link }}" readonly x-on:focus="$el.select()">
        <button type="button" class="button" x-on:click="copy(@js(__('The link is copied.')))">{{ __('Copy link') }}</button>
        <button type="button" class="button-2" x-show="canSend" style="display:none" x-on:click="pass()">{{ __('Send') }}</button></div>
    <form method="post" action="{{ route('wishlist.unshare') }}" class="mt-3 text-sm text-muted">@csrf @method('delete'){{ __('They see your first name and the products.') }} <button class="link">{{ __('Stop sharing') }}</button></form>
</div>
@else
<form method="post" action="{{ route('wishlist.share') }}" class="mb-8 flex flex-wrap items-center gap-x-4 gap-y-2">@csrf<button class="button-2">{{ __('Share the list') }}</button><span class="text-sm text-muted">{{ __('You get a link for family and friends, as a list of presents.') }}</span></form>
@endif
@if ($items)
<ul class="grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 xl:grid-cols-3" x-data="swatches">@foreach ($items as $item)<x-card :item="$item"><form method="post" action="{{ route('wishlist.remove', $item['item']) }}">@csrf @method('delete')<button class="mt-1 text-sm text-muted underline underline-offset-4 hover:text-ink">{{ __('Remove') }}</button></form></x-card>@endforeach</ul>
@else<p>{{ __('You have no items in your wish list.') }}</p>@endif
@endsection
