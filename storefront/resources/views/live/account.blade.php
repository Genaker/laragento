@inject('shop', 'App\Shop')
@inject('saved', 'App\Saved')
@php $state = $saved->state(); $compared = count($state['compared']); $wishes = count((array) $state['wishes']); @endphp
<script type="application/json" id="saved">@json($state)</script>
            <a href="{{ route('compare') }}" class="icon-button" x-data x-show="$store.saved.compared.length" @if (! $compared) style="display:none" @endif aria-label="{{ __('Compare Products') }}" title="{{ __('Compare Products') }}"><x-icon name="compare" />
                <span class="badge absolute right-0 top-0.5" x-text="$store.saved.compared.length">{{ $compared }}</span></a>
            <a href="{{ route('wishlist') }}" class="icon-button max-sm:hidden" x-data aria-label="{{ __('My Wish List') }}" title="{{ __('My Wish List') }}"><x-icon name="heart" />
                <span class="badge absolute right-0 top-0.5" x-show="$store.saved.count" x-text="$store.saved.count" @if (! $wishes) style="display:none" @endif>{{ $wishes }}</span></a>
            <a href="{{ route($shop->customer() ? 'account' : 'login') }}" class="icon-button" aria-label="{{ $shop->customer() ? __('My Account') : __('Sign In') }}" title="{{ $shop->customer() ? "{$shop->customer()->firstname} {$shop->customer()->lastname}" : __('Sign In') }}"><x-icon name="user" /></a>
            <a href="{{ route('cart') }}" class="icon-button -mr-3" x-data x-on:click.prevent="$dispatch('open-cart')" aria-label="{{ __('My Cart') }}"><x-icon name="bag" />
                <span class="badge absolute right-0 top-0.5" x-show="$store.cart.count > 0" x-text="$store.cart.count" @if (! $shop->cart()?->items_qty) style="display:none" @endif id="cart-count">{{ (float) $shop->cart()?->items_qty }}</span></a>
