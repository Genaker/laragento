@inject('shop', 'App\Shop')
<ul class="space-y-2">
@if ($shop->customer())<li><a href="{{ route('account') }}">{{ __('My Account') }}</a></li><li><a href="{{ route('orders') }}">{{ __('My Orders') }}</a></li><li><a href="{{ route('wishlist') }}">{{ __('My Wish List') }}</a></li><li><form method="post" action="{{ route('logout') }}">@csrf<button class="hover:underline">{{ __('Sign Out') }}</button></form></li>
            @else<li><a href="{{ route('login') }}">{{ __('Sign In') }}</a></li><li><a href="{{ route('create') }}">{{ __('Create an Account') }}</a></li>@endif</ul>
