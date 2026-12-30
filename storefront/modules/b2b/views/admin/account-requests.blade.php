@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Account requests') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }} <x-badge :tone="['waiting' => 'wait', 'approved' => 'good', 'rejected' => 'bad'][$request->state]">{{ app(Laragento\B2B\Admin\AccountRequestGrid::class)->states()[$request->state] }}</x-badge></h1>
<div class="grid items-start gap-5 lg:grid-cols-3">
    <section class="rounded-2xl bg-white p-6"><h2 class="mb-3 font-semibold">{{ __('What the visitor has written') }}</h2>
        <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">@foreach ([__('Email') => $request->email, __('Company') => $request->company, __('Phone Number') => $request->telephone, __('Date') => $format->time($request->created_at), __('Admin') => $request->author, __('Answer') => $request->answer] as $label => $value)@if ((string) $value !== '')<dt class="text-muted">{{ $label }}</dt><dd class="min-w-0 break-words">{{ $value }}</dd>@endif @endforeach</dl>
        @if ($request->message)<p class="mt-4 whitespace-pre-line break-words">{{ $request->message }}</p>@endif
        @if ($request->customer_id)<p class="mt-4"><a class="link" href="{{ route('admin.show', ['customers', $request->customer_id]) }}">{{ __('Customer') }}</a></p>@endif</section>
    @if ($request->state === 'waiting')<div class="space-y-5 lg:col-span-2">
        <form method="post" action="{{ route('admin.requests.approve', $request->id) }}" class="rounded-2xl bg-white p-6">@csrf<h2 class="mb-3 font-semibold">{{ __('New customer') }}</h2>@include('b2b.customer-form')<button class="button">{{ __('Approve') }}</button></form>
        <form method="post" action="{{ route('admin.requests.reject', $request->id) }}" class="rounded-2xl bg-white p-6">@csrf<label class="mb-3 block">{{ __('Answer for the visitor, if you want') }}<textarea class="field" name="answer" rows="2" maxlength="5000">{{ old('answer') }}</textarea></label><button class="button-2">{{ __('Reject') }}</button></form></div>@endif
</div>
@endsection
