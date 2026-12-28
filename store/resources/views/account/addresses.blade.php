@extends('account.frame')
@section('title', __('Address Book'))
@section('account')
<script type="application/json" id="regions">@json(App\Shop::regions($countries))</script>
<div class="mb-8 grid gap-6 md:grid-cols-3">@foreach ($addresses as $one)<div>@if ($one['is_shipping'])<b>{{ __('Default') }}</b>@endif<x-lines :address="$one" /><a href="{{ route('addresses', $one['id']) }}">{{ __('Edit') }}</a>
    <form method="post" action="{{ route('addresses.delete', $one['id']) }}" class="inline">@csrf @method('delete')<button class="ml-2 link">{{ __('Delete') }}</button></form></div>@endforeach</div>
<h2 class="mb-3 text-lg font-semibold">{{ $address ? __('Edit Address') : __('Add New Address') }}</h2>
<form method="post" action="{{ route('addresses.save', $address['id'] ?? null) }}" class="max-w-xl">@csrf<x-address name="address" :address="$address ?? []" :countries="$countries" /><label class="my-4 block"><input type="checkbox" name="is_default" value="1" @checked($address['is_shipping'] ?? false)> {{ __('Use as my default address') }}</label><button class="button">{{ __('Save Address') }}</button></form>
@endsection
