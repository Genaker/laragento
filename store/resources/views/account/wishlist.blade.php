@extends('account.frame')
@section('title', __('My Wish List'))
@section('account')
@if ($items)
<ul class="grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 xl:grid-cols-3" x-data="swatches">@foreach ($items as $item)<x-card :item="$item"><form method="post" action="{{ route('wishlist.remove', $item['item']) }}">@csrf @method('delete')<button class="mt-1 text-sm text-muted underline underline-offset-4 hover:text-ink">{{ __('Remove') }}</button></form></x-card>@endforeach</ul>
@else<p>{{ __('You have no items in your wish list.') }}</p>@endif
@endsection
