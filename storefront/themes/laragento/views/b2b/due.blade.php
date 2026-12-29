{{-- in the slot account.order --}}
@if ($due = app(App\B2B\PaymentTerms::class)->due($order['number']))<p class="mt-4">{{ __('Pay until') }}: <b>{{ $due }}</b></p>@endif
