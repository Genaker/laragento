{{-- in the slots account.order and admin.order --}}
@if ($details = app(Laragento\B2B\OrderDetails::class)->of($order['number']))<div class="mt-4 rounded-2xl bg-white p-6">@foreach ($details as $label => $value)<p>{{ $label }}: <b>{{ $value }}</b></p>@endforeach</div>@endif
