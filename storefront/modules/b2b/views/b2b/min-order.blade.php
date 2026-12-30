{{-- in the slot cart.totals --}}
@if ($cart && ($missing = app(Laragento\B2B\MinimumOrder::class)->missing($cart)) > 0)<p class="note mt-4">{{ __('The smallest order is :sum', ['sum' => $shop->money(app(Laragento\B2B\MinimumOrder::class)->of((int) $cart->customer_id))]) }}. {{ __('Add products for :sum more.', ['sum' => $shop->money($missing)]) }}</p>@endif
