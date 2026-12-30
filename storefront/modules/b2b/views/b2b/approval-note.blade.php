{{-- in the slot checkout.button --}}
@if (($customer = app(App\Shop::class)->customer()) && app(Laragento\B2B\OrderApprovals::class)->needed((int) $customer->entity_id, (float) $totals['total']))<p class="note">{{ __('A supervisor of your company must approve this order. Until then it waits.') }}</p>@endif
