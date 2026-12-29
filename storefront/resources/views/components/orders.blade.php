@props(['orders'])
@inject('shop', 'App\Shop')
@if ($orders['items'])
<table class="w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ __('Order #') }}</th><th>{{ __('Date') }}</th><th>{{ __('Order Total') }}</th><th>{{ __('Status') }}</th><th></th></tr>
@foreach ($orders['items'] as $order)<tr class="border-b border-line"><td class="py-2">{{ $order['number'] }}</td><td>{{ \Illuminate\Support\Str::before($order['date'], ' ') }}</td><td>{{ $shop->sum($order['grand_total'], $order['currency']) }}</td><td>{{ __($order['status']) }}</td><td><a href="{{ route('order', $order['number']) }}">{{ __('View Order') }}</a></td></tr>@endforeach</table>
@else<p>{{ __('You have placed no orders.') }}</p>@endif
