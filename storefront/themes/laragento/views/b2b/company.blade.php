@extends('account.frame')
@section('title', $company->name)
@inject('shop', 'App\Shop')
@section('account')
<h2 class="mb-2 text-lg font-semibold">{{ __('Customers') }}: {{ count($customers) }}</h2>
<div class="overflow-x-auto"><table class="w-full">@foreach ($customers as $customer)<tr class="border-b border-line"><td class="py-2">{{ $customer->firstname }} {{ $customer->lastname }}<div class="text-sm text-muted">{{ $customer->email }}</div></td><td>@if ($customer->is_supervisor)<x-badge tone="good">{{ __('Supervisor') }}</x-badge>@endif</td>
    <td><a class="link" href="{{ route('company', ['customer' => $customer->entity_id]) }}">{{ __('Orders') }}</a></td>
    <td class="text-right">@if (! $customer->is_supervisor)<form method="post" action="{{ route('company.remove', $customer->entity_id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove :name from the company?', ['name' => "{$customer->firstname} {$customer->lastname}"]) }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form>@endif</td></tr>@endforeach</table></div>
<details class="mt-4" @if ($errors->any()) open @endif><summary class="cursor-pointer link">{{ __('Add a customer') }}</summary><form method="post" action="{{ route('company.add') }}" class="mt-3 max-w-md space-y-3">@csrf
    @foreach (['firstname' => __('First Name'), 'lastname' => __('Last Name'), 'email' => __('Email')] as $field => $label)<label class="block">{{ $label }}<input class="field" name="{{ $field }}" type="{{ $field === 'email' ? 'email' : 'text' }}" maxlength="255" value="{{ old($field) }}" autocomplete="off" required></label>@endforeach
    <p class="text-sm text-muted">{{ __('The customer gets a letter with a link to set the password') }}</p><button class="button">{{ __('Add') }}</button></form></details>
<h2 class="mb-2 mt-8 text-lg font-semibold">{{ __('Orders') }}@if ($one): {{ $customers[$one]->firstname }} {{ $customers[$one]->lastname }} <a class="link text-sm font-normal" href="{{ route('company') }}">{{ __('All') }}</a>@endif</h2>
@if ($orders['items'])<div class="overflow-x-auto"><table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Order #') }}</th><th>{{ __('Date') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Order Total') }}</th><th>{{ __('Status') }}</th></tr>
@foreach ($orders['items'] as $order)<tr class="border-b border-line"><td class="py-2"><a class="link" href="{{ route('company.order', [$order['customer'], $order['number']]) }}">{{ $order['number'] }}</a></td><td>{{ $order['date'] }}</td><td>{{ $customers[$order['customer']]->firstname }} {{ $customers[$order['customer']]->lastname }}</td><td>{{ $shop->sum($order['grand_total'], $order['currency']) }}</td><td>{{ __($order['status']) }}</td></tr>@endforeach</table></div>
@else<p>{{ __('There are no orders.') }}</p>@endif
@if ($orders['pages'] > 1)<nav class="mt-4 flex gap-4">@if ($orders['page'] > 1)<a class="link" rel="prev" href="{{ route('company', array_filter(['customer' => $one, 'p' => $orders['page'] - 1])) }}">← {{ __('Previous') }}</a>@endif<span>{{ $orders['page'] }} / {{ $orders['pages'] }}</span>@if ($orders['page'] < $orders['pages'])<a class="link" rel="next" href="{{ route('company', array_filter(['customer' => $one, 'p' => $orders['page'] + 1])) }}">{{ __('Next') }} →</a>@endif</nav>@endif
@endsection
