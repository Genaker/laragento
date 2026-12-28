@inject('shop', 'App\Shop')
<a href="{{ route($shop->customer() ? 'account' : 'login') }}" class="icon-button" aria-label="{{ $shop->customer() ? __('My Account') : __('Sign In') }}" title="{{ $shop->customer() ? "{$shop->customer()->firstname} {$shop->customer()->lastname}" : __('Sign In') }}"><x-icon name="user" /></a>
            <a href="{{ route('cart') }}" class="icon-button -mr-3" x-data x-on:click.prevent="$dispatch('open-cart')" aria-label="{{ __('My Cart') }}"><x-icon name="bag" />
                <span class="badge absolute right-0 top-0.5" x-show="$store.cart.count > 0" x-text="$store.cart.count" @if (! $shop->cart()?->items_qty) style="display:none" @endif id="cart-count">{{ (float) $shop->cart()?->items_qty }}</span></a>
