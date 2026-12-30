@extends('account.frame')
@section('title', __('Order # :number', ['number' => $order['number']]))
@section('account')
<p class="mb-3"><a class="link" href="{{ route('company') }}">← {{ __('My Company') }}</a></p>
<p class="mb-3">{{ $customer->firstname }} {{ $customer->lastname }}, {{ $customer->email }}</p>
@if (Route::has('company.approve') && $canApprove && app(Laragento\B2B\OrderApprovals::class)->isWaiting($order['number']))<div class="note mb-5 space-y-3"><p>{{ __('This order waits for your approval.') }}</p>
    <form method="post" action="{{ route('company.approve', [$customer->entity_id, $order['number']]) }}">@csrf<button class="button">{{ __('Approve') }}</button></form>
    <form method="post" action="{{ route('company.reject', [$customer->entity_id, $order['number']]) }}" class="flex max-w-lg items-end gap-3">@csrf<label class="grow">{{ __('Why not, if you want') }}<input class="field" name="comment" maxlength="2000"></label><button class="button-2">{{ __('Reject') }}</button></form></div>@endif
<x-order :order="$order" />
@endsection
