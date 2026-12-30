{{-- in the slot cart.bottom --}}
@if (app(Laragento\OneClick\OneClick::class)->isAt('cart'))<div class="mt-5 border-t border-line pt-4"><a class="button-2 block w-full text-center" href="{{ route('one-click') }}">{{ __('Order in one click') }}</a><p class="mt-2 text-sm text-muted">{{ __('Leave your contact, and we call you back.') }}</p></div>@endif
