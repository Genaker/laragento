@extends('account.frame')
@section('title', __('My Product Alerts'))
@section('account')
<p class="mb-6 text-muted">{{ __('We write to you when these products are back in stock or cost less.') }}</p>
@if ($items)
<ul class="divide-y divide-line">@foreach ($items as $item)<li class="flex items-center gap-4 py-4">
    <span class="grow"><a class="font-semibold" href="/{{ $item['url'] }}">{{ $item['name'] }}</a><br><span class="text-sm text-muted">{{ $item['alert'] === 'stock' ? __('Back in stock') : __('Lower price') }} · {{ $item['since'] }}</span></span>
    <form method="post" action="{{ route('alerts.remove', [$item['alert'], $item['id']]) }}">@csrf @method('delete')<button class="link text-sm">{{ __('Remove') }}</button></form></li>@endforeach</ul>
@else<p>{{ __('You wait for nothing now.') }}</p>@endif
@endsection
