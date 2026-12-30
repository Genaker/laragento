{{-- in the slot cart.item --}}
@if ($text = app(Laragento\B2B\Units::class)->text($item['product'], $item['qty']))<div class="text-sm text-muted">= {{ $text }}</div>@endif
