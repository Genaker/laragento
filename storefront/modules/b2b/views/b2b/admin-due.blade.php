{{-- in the slot admin.order --}}
@if ($due = app(Laragento\B2B\PaymentTerms::class)->due($order['number']))<p class="rounded-2xl bg-white p-6">{{ __('Pay until') }}: <b>{{ $due }}</b></p>@endif
