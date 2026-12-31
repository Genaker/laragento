<?php

use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;
use Laragento\Api;
use Laragento\Balances\Http\AdminBalanceController;
use Laragento\Balances\Http\CreditController;

// a code of a gift card cannot be guessed, and nobody has many tries
Route::put('checkout/credit', [CreditController::class, 'change'])->middleware('throttle:20,1,checkout-credit')->name('credit');
Route::middleware(SignedIn::class)->controller(CreditController::class)->prefix('customer/balance')->group(function () {
    Route::get('/', 'show')->name('balance');
    Route::post('card', 'check')->middleware('throttle:10,1,card')->name('balance.card');
});

if (config('admin.path') !== '') {
    Route::prefix(config('admin.path'))->group(function () {
        Route::controller(AdminBalanceController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('gift-cards', 'create')->name('admin.gift-cards.create');
            Route::post('balances/{id}', 'change')->where('id', Api::ID)->name('admin.balances.change');
            Route::post('customers/{customer}/{kind}', 'customer')->where('customer', Api::ID)->whereIn('kind', ['store-credit', 'points'])->name('admin.balances.customer');
        });
    });
}
