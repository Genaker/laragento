@extends('account.frame')
@section('title', __('My Balance'))
@section('account')
@foreach ($balances as $one)
<section class="panel mb-6"><h2 class="mb-1 font-semibold">{{ app(Laragento\Balances\Balances::class)->label($one['balance']) }}</h2>
    <p class="mb-3 text-2xl font-bold" data-balance="{{ $one['balance']->kind }}">{{ app(Laragento\Balances\Balances::class)->text($one['balance']->kind, $one['balance']->amount) }}@if ($one['balance']->kind === 'points') <span class="text-base font-normal text-muted">= {{ $format->cents($one['worth']) }}</span>@endif</p>
    @if (count($one['changes']))@include('enterprise.changes', ['changes' => $one['changes'], 'kind' => $one['balance']->kind])@endif</section>
@endforeach
@if (app(Laragento\Balances\Balances::class)->isOn('gift-cards'))<form method="post" action="{{ route('balance.card') }}" class="max-w-md">@csrf<label>{{ __('How much is on a gift card') }}<input class="field" name="code" autocomplete="off" required></label><button class="button-2 mt-3">{{ __('Check') }}</button></form>@endif
@endsection
