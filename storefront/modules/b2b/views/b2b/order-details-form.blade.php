{{-- in the slot checkout.payment --}}
@inject('details', 'Laragento\B2B\OrderDetails')
<section class="grid gap-3 sm:grid-cols-2">
    @if ($details->isOn('po-number'))<label>{{ __('Purchase order number') }}<input class="field" name="po_number" maxlength="{{ $details::LONGEST_NUMBER }}" value="{{ old('po_number') }}" autocomplete="off"><span class="text-sm text-muted">{{ __('From your own system, if you have one') }}</span></label>@endif
    @if ($details->isOn('delivery-date') && ! $cart->is_virtual)<label>{{ __('Wanted day of delivery') }}<input class="field" type="date" name="delivery_date" min="{{ $details->earliest() }}" value="{{ old('delivery_date') }}"></label>@endif
</section>
