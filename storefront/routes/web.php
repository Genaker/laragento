<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\WishlistController;
use Illuminate\Support\Facades\Route;

// the addresses are the ones of Magento
Route::get('/', [PageController::class, 'home'])->name('home');
Route::get('catalogsearch/result', [PageController::class, 'search'])->name('search');
Route::get('search/suggest', [PageController::class, 'suggest'])->middleware('throttle:120,1')->name('suggest');
Route::post('change', [PageController::class, 'change'])->name('change');
Route::get('swatches', [PageController::class, 'swatches'])->name('swatches');
Route::post('review/{id}', [PageController::class, 'review'])->whereNumber('id')->middleware('throttle:10,1')->name('review');
Route::get('media/{path}', [PageController::class, 'media'])->where('path', '.*');
Route::get('img/{width}/{path}', [PageController::class, 'picture'])->whereNumber('width')->where('path', '.*');

Route::controller(WishlistController::class)->group(function () {
    Route::get('wishlist', 'show')->name('wishlist');
    Route::post('wishlist/{product}', 'add')->whereNumber('product')->name('wishlist.add');
    Route::delete('wishlist/{item}', 'remove')->whereNumber('item')->name('wishlist.remove');
    Route::post('newsletter', 'newsletter')->middleware('throttle:10,1')->name('newsletter');
});

Route::get('checkout/cart', [CartController::class, 'show'])->name('cart');
Route::post('checkout/cart', [CartController::class, 'add'])->name('cart.add');
Route::put('checkout/cart', [CartController::class, 'update'])->name('cart.update');
Route::put('checkout/coupon', [CartController::class, 'coupon'])->middleware('throttle:20,1')->name('coupon');

Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout');
Route::post('checkout/totals', [CheckoutController::class, 'totals'])->name('checkout.totals');
Route::post('checkout', [CheckoutController::class, 'place'])->name('checkout.place');
// some providers send the customer back with a form, without the cookie of the session: the same address again brings it
Route::post('checkout/paid', fn () => redirect()->route('checkout.paid', status: 303))->withoutMiddleware('web');
Route::get('checkout/paid', [CheckoutController::class, 'paid'])->name('checkout.paid');
Route::post('checkout/canceled', fn () => redirect()->route('checkout.canceled', status: 303))->withoutMiddleware('web');
Route::get('checkout/canceled', [CheckoutController::class, 'canceled'])->name('checkout.canceled');
Route::get('checkout/pay', [CheckoutController::class, 'pay'])->name('checkout.pay');
Route::get('checkout/success', [CheckoutController::class, 'success'])->name('checkout.success');

Route::prefix('customer')->controller(AccountController::class)->group(function () {
    Route::get('login', 'loginForm')->name('login');
    Route::post('login', 'login')->middleware('throttle:20,1');
    Route::get('create', 'createForm')->name('create');
    Route::post('create', 'create')->middleware('throttle:20,1');
    Route::post('logout', 'logout')->name('logout');
    Route::get('account', 'account')->name('account');
    Route::get('forgot', 'forgotForm')->name('forgot');
    Route::post('forgot', 'forgot')->middleware('throttle:5,1');
    Route::get('reset/{id}/{mark}', 'resetForm')->whereNumber('id')->middleware('signed:relative')->name('reset');
    Route::post('reset/{id}/{mark}', 'reset')->whereNumber('id')->middleware(['signed:relative', 'throttle:10,1']);
    Route::put('profile', 'profile')->middleware('throttle:10,1')->name('profile');
    Route::post('orders/{number}/again', 'again')->name('again');
    Route::put('password', 'password')->middleware('throttle:10,1')->name('password');
    Route::get('orders', 'orders')->name('orders');
    Route::get('orders/{number}', 'order')->name('order');
    Route::get('addresses/{id?}', 'addresses')->whereNumber('id')->name('addresses');
    Route::post('addresses/{id?}', 'saveAddress')->whereNumber('id')->name('addresses.save');
    Route::delete('addresses/{id}', 'deleteAddress')->whereNumber('id')->name('addresses.delete');
});

Route::get('robots.txt', [SeoController::class, 'robots'])->name('robots');
Route::get('sitemap.xml', [SeoController::class, 'index'])->name('sitemap');
Route::get('sitemap-{part}.xml', [SeoController::class, 'part'])->where('part', '[a-z]+(-\d+)?');

// products, categories and pages: Magento knows what is at the address
Route::get('{path}', [PageController::class, 'show'])->where('path', '.*')->name('page');
