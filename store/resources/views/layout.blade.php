@inject('shop', 'App\Shop')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head><x-head :title="$__env->yieldContent('title') ? html_entity_decode($__env->yieldContent('title')) : config('app.name')" :description="html_entity_decode($__env->yieldContent('description'))" /></head>
<body x-data class="@yield('body')">
<a href="#content" class="sr-only focus:not-sr-only">{{ __('Skip to Content') }}</a>
<div class="bg-ink text-sm text-white/90">
    <div class="wrap flex items-center justify-between gap-4 py-2">
        <p class="hidden items-center gap-2 sm:flex"><x-icon name="truck" class="h-4 w-4" /> {{ __('A demonstration of Laragento: Laravel on the database of Magento') }}</p>
        <div class="ml-auto flex items-center gap-5">
            @if (count($shop->views()) > 1)
                <x-switcher name="store" :label="__('Language')" :chosen="$shop->view()['code']" :options="array_column($shop->views(), 'name', 'code')" />
            @endif
            @if (count($shop->currencies()) > 1)
                <x-switcher name="currency" :label="__('Currency')" :chosen="$shop->currency()" :options="array_combine(array_keys($shop->currencies()), array_keys($shop->currencies()))" />
            @endif
        </div>
    </div>
</div>
<header class="sticky top-0 z-30 border-b border-line bg-white/95 backdrop-blur" x-data="{ isMenu: false, isSearch: false }" x-on:keydown.escape="isMenu = isSearch = false">
    <div class="wrap flex min-h-[4.5rem] items-center gap-2">
        <button class="icon-button -ml-3 lg:hidden" x-on:click="isMenu = !isMenu" x-bind:aria-expanded="isMenu" aria-label="{{ __('Menu') }}"><x-icon name="menu" /></button>
        <x-logo class="lg:mr-8" />
        <nav class="absolute inset-x-0 top-full max-h-[calc(100dvh-4.5rem)] overflow-auto border-b border-line bg-white px-4 lg:static lg:block lg:max-h-none lg:overflow-visible lg:border-0 lg:px-0" x-bind:class="isMenu || 'hidden'" aria-label="{{ __('Menu') }}">
            <ul class="lg:flex">@foreach ($menu as $one)<x-menu :one="$one" />@endforeach</ul>
        </nav>
        <div class="ml-auto flex items-center">
            <button class="icon-button" x-on:click="isSearch = !isSearch; isSearch && $nextTick(() => document.getElementById('search').focus())" x-bind:aria-expanded="isSearch" aria-label="{{ __('Search') }}"><x-icon name="search" /></button>
            <a href="{{ route($shop->customer() ? 'account' : 'login') }}" class="icon-button" aria-label="{{ $shop->customer() ? __('My Account') : __('Sign In') }}" title="{{ $shop->customer() ? "{$shop->customer()->firstname} {$shop->customer()->lastname}" : __('Sign In') }}"><x-icon name="user" /></a>
            <a href="{{ route('cart') }}" class="icon-button -mr-3" x-data x-on:click.prevent="$dispatch('open-cart')" aria-label="{{ __('My Cart') }}"><x-icon name="bag" />
                <span class="badge absolute right-0 top-0.5" x-show="$store.cart.count > 0" x-text="$store.cart.count" @if (! $shop->cart()?->items_qty) style="display:none" @endif id="cart-count">{{ (float) $shop->cart()?->items_qty }}</span></a>
        </div>
    </div>
    <div class="absolute inset-x-0 top-full border-b border-line bg-white shadow-xl shadow-black/5" x-show="isSearch" x-transition.opacity style="display:none" x-on:click.outside="isSearch = false" x-data="search">
        <div class="wrap max-w-3xl py-6">
            <form action="{{ route('search') }}" role="search" class="relative"><x-icon name="search" class="absolute left-4 top-3.5 text-muted" />
                <input class="field rounded-full py-3 pl-12 text-lg" type="search" name="q" id="search" x-on:input.debounce.250ms="ask($el.value)" value="{{ request()->routeIs('search') ? request('q') : '' }}" placeholder="{{ __('Search entire store here...') }}" aria-label="{{ __('Search') }}" autocomplete="off" required></form>
            <div class="mt-4" x-html="found" aria-live="polite"></div>
        </div>
    </div>
</header>
<main id="content" class="wrap min-h-[60vh] py-6 md:py-8">
    @hasSection('crumbs')<nav class="mb-5 flex flex-wrap gap-x-2 text-sm text-muted [&_b]:font-medium [&_b]:text-ink" aria-label="{{ __('Breadcrumbs') }}"><a href="{{ route('home') }}">{{ __('Home') }}</a> @yield('crumbs')</nav>@endif
    @if (session('message'))<p class="note note-good" role="status">{{ session('message') }}</p>@endif
    @foreach ($errors->all() as $error)<p class="note note-bad" role="alert">{{ __($error) }}</p>@endforeach
    @yield('content')
</main>
<footer class="mt-20 bg-soft">
    <div class="wrap grid gap-8 py-14 md:grid-cols-4">
        <div class="md:col-span-2"><x-logo /><p class="mt-3 max-w-sm text-muted">{{ __('A demonstration of Laragento: Laravel on the database of Magento') }}</p>
            <form method="post" action="{{ route('newsletter') }}" class="mt-6 flex max-w-sm gap-2">@csrf<input class="field bg-white" type="email" name="email" placeholder="{{ __('Enter your email address') }}" aria-label="{{ __('Sign Up for Our Newsletter:') }}" autocomplete="email" required><button class="button-2 shrink-0">{{ __('Subscribe') }}</button></form></div>
        <ul class="space-y-2"><li><a href="/about-us">{{ __('About us') }}</a></li><li><a href="/customer-service">{{ __('Customer Service') }}</a></li><li><a href="/privacy-policy-cookie-restriction-mode">{{ __('Privacy and Cookie Policy') }}</a></li></ul>
        <ul class="space-y-2">
            @if ($shop->customer())<li><a href="{{ route('account') }}">{{ __('My Account') }}</a></li><li><a href="{{ route('orders') }}">{{ __('My Orders') }}</a></li><li><form method="post" action="{{ route('logout') }}">@csrf<button class="hover:underline">{{ __('Sign Out') }}</button></form></li>
            @else<li><a href="{{ route('login') }}">{{ __('Sign In') }}</a></li><li><a href="{{ route('create') }}">{{ __('Create an Account') }}</a></li>@endif</ul>
    </div>
</footer>
{{-- messages of what was done without a new page --}}
<div class="pointer-events-none fixed inset-x-4 bottom-4 z-50 flex justify-center" aria-live="polite"><p class="note pointer-events-auto mb-0 rounded-full px-6 shadow-xl" x-show="$store.message.text" x-transition style="display:none" x-bind:class="$store.message.isError ? 'note-bad' : 'bg-ink text-white'" x-text="$store.message.text" role="status"></p></div>
<div x-data="minicart" x-on:cart.window="update($event.detail); open()" x-on:open-cart.window="open()" x-on:keydown.escape.window="isOpen = false" id="cart-drawer">
    <div class="fixed inset-0 z-40 bg-ink/40" x-show="isOpen" x-transition.opacity style="display:none" x-on:click="isOpen = false"></div>
    <section class="fixed inset-y-0 right-0 z-40 flex w-full max-w-md flex-col bg-white shadow-2xl transition duration-300" x-bind:class="isOpen ? '' : 'invisible translate-x-full'" style="visibility:hidden" x-bind:style="{ visibility: null }" role="dialog" aria-modal="true" aria-label="{{ __('Shopping Cart') }}">
        <div class="flex items-center justify-between border-b border-line px-6 py-4"><h2 class="text-xl font-bold">{{ __('Shopping Cart') }}</h2><button class="icon-button -mr-3" x-on:click="isOpen = false" x-ref="close" aria-label="{{ __('Close') }}"><x-icon name="close" /></button></div>
        <div class="flex min-h-0 grow flex-col" x-ref="body"><x-minicart :shop="$shop" /></div>
    </section>
</div>
</body>
</html>
