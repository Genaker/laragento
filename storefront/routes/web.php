<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AddressController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\CompareController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ForgottenPasswordController;
use App\Http\Controllers\GuestOrderController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PartsController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PictureController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\StoreViewController;
use App\Http\Controllers\WishlistController;
use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;
use Laragento\Api;

// the addresses are the ones of Magento
Route::get('/', [PageController::class, 'home'])->name('home');
Route::get('catalogsearch/result', [SearchController::class, 'show'])->name('search');
Route::get('search/suggest', [SearchController::class, 'suggest'])->middleware('throttle:120,1,search-suggest')->name('suggest');
Route::post('change', StoreViewController::class)->name('change');
Route::get('parts', PartsController::class)->name('parts');
Route::get('swatches', [ProductController::class, 'swatches'])->name('swatches');
Route::get('stock/{id}', [ProductController::class, 'stock'])->where('id', Api::ID)->middleware('throttle:120,1,stock')->name('stock');
Route::post('review/{id}', [ProductController::class, 'review'])->where('id', Api::ID)->middleware(['throttle:10,1,review', 'captcha:review'])->name('review');
Route::get('media/{path}', [PictureController::class, 'original'])->where('path', '.*')->name('media');
Route::get('img/{width}/{path}', [PictureController::class, 'resized'])->where('width', Api::ID)->where('path', '.*')->name('picture');

Route::controller(WishlistController::class)->group(function () {
    Route::get('wishlist', 'show')->middleware(SignedIn::class)->name('wishlist');
    Route::get('wishlist/shared/index/code/{code}', 'shared')->name('wishlist.shared');
    Route::post('wishlist/share', 'share')->middleware(SignedIn::class)->name('wishlist.share');
    Route::delete('wishlist/share', 'unshare')->middleware(SignedIn::class)->name('wishlist.unshare');
    Route::post('wishlist/{product}', 'add')->where('product', Api::ID)->name('wishlist.add');
    Route::delete('wishlist/{item}', 'remove')->where('item', Api::ID)->name('wishlist.remove');
});
Route::controller(CompareController::class)->group(function () {
    Route::get('catalog/product_compare', 'show')->name('compare');
    Route::post('compare/{product}', 'add')->where('product', Api::ID)->name('compare.add');
    Route::delete('compare/{product}', 'remove')->where('product', Api::ID)->name('compare.remove');
    Route::delete('compare', 'clear')->name('compare.clear');
});
Route::post('alerts/{type}/{product}', [AlertController::class, 'add'])->whereIn('type', ['stock', 'price'])->where('product', Api::ID)->name('alerts.add');
Route::controller(ContactController::class)->group(function () {
    Route::get('contact', 'show')->name('contact');
    Route::post('contact', 'send')->middleware(['throttle:5,1,contact', 'captcha:contact']);
});
Route::controller(GuestOrderController::class)->prefix('sales/guest')->group(function () {
    Route::get('form', 'form')->name('guest.form');
    Route::post('form', 'find')->middleware(['throttle:10,1,form', 'captcha:order']);
    Route::get('view', 'show')->name('guest.order');
});
Route::post('newsletter', NewsletterController::class)->middleware('throttle:10,1,newsletter')->name('newsletter');

Route::get('checkout/cart', [CartController::class, 'show'])->name('cart');
Route::post('checkout/cart', [CartController::class, 'add'])->name('cart.add');
Route::put('checkout/cart', [CartController::class, 'update'])->name('cart.update');
Route::put('checkout/coupon', [CartController::class, 'coupon'])->middleware('throttle:20,1,checkout-coupon')->name('coupon');

Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout');
Route::post('checkout/totals', [CheckoutController::class, 'totals'])->name('checkout.totals');
Route::post('checkout', [CheckoutController::class, 'place'])->name('checkout.place');
// some providers send the customer back with a form, without the cookie of the session: the same address again brings it
Route::post('checkout/paid', fn () => redirect()->route('checkout.paid', status: 303))->withoutMiddleware('web');
Route::get('checkout/paid', [PaymentController::class, 'paid'])->name('checkout.paid');
Route::post('checkout/canceled', fn () => redirect()->route('checkout.canceled', status: 303))->withoutMiddleware('web');
Route::get('checkout/canceled', [PaymentController::class, 'canceled'])->name('checkout.canceled');
Route::get('checkout/pay', [PaymentController::class, 'pay'])->name('checkout.pay');
Route::get('checkout/success', [CheckoutController::class, 'success'])->name('checkout.success');

Route::prefix('customer')->group(function () {
    Route::controller(LoginController::class)->group(function () {
        Route::get('login', 'show')->name('login');
        Route::post('login', 'login')->middleware(['throttle:20,1,login', 'captcha:login']);
        Route::get('create', 'create')->name('create');
        Route::post('create', 'register')->middleware(['throttle:20,1,create', 'captcha:register']);
        Route::get('confirm/{id}/{key}', 'confirm')->where('id', Api::ID)->middleware('signed')->name('confirm');
        Route::post('logout', 'logout')->name('logout');
    });
    Route::controller(ForgottenPasswordController::class)->group(function () {
        Route::get('forgot', 'show')->name('forgot');
        Route::post('forgot', 'send')->middleware(['throttle:5,1,forgot', 'captcha:forgot']);
        Route::get('reset/{id}/{mark}', 'edit')->where('id', Api::ID)->middleware('signed:relative')->name('reset');
        Route::post('reset/{id}/{mark}', 'update')->where('id', Api::ID)->middleware(['signed:relative', 'throttle:10,1,reset']);
    });
    Route::middleware(SignedIn::class)->group(function () {
        Route::controller(AccountController::class)->group(function () {
            Route::get('account', 'show')->name('account');
            Route::put('profile', 'profile')->middleware('throttle:10,1,profile')->name('profile');
            Route::put('password', 'password')->middleware('throttle:10,1,password')->name('password');
            Route::get('orders', 'orders')->name('orders');
            Route::get('orders/{number}', 'order')->name('order');
            Route::post('orders/{number}/again', 'again')->name('again');
        });
        Route::controller(AlertController::class)->group(function () {
            Route::get('alerts', 'show')->name('alerts');
            Route::delete('alerts/{type}/{product}', 'remove')->whereIn('type', ['stock', 'price'])->where('product', Api::ID)->name('alerts.remove');
        });
        Route::controller(AddressController::class)->group(function () {
            Route::get('addresses/{id?}', 'show')->where('id', Api::ID)->name('addresses');
            Route::post('addresses/{id?}', 'save')->where('id', Api::ID)->name('addresses.save');
            Route::delete('addresses/{id}', 'delete')->where('id', Api::ID)->name('addresses.delete');
        });
    });
});

// the links in the e-mails that Magento sends about a price or the stock
Route::get('productalert/unsubscribe/{path?}', fn () => redirect()->route('alerts'))->where('path', '.*');

Route::get('robots.txt', [SeoController::class, 'robots'])->name('robots');
Route::get('sitemap.xml', [SeoController::class, 'index'])->name('sitemap');
Route::get('sitemap-{part}.xml', [SeoController::class, 'part'])->where('part', '[a-z]+(-\d+)?')->name('sitemap.part');

if (config('admin.path') !== '') {
    require __DIR__.'/admin.php';
}

// products, categories and pages: Magento knows what is at the address. It is asked last, also after the routes that modules add later
Route::get('{path}', [PageController::class, 'show'])->where('path', '.*')->name('page')->fallback();
