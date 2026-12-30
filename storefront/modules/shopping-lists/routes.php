<?php

use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;
use Laragento\ShoppingLists\ShoppingListController;

Route::middleware(['web', SignedIn::class])->controller(ShoppingListController::class)->prefix('customer/lists')->group(function () {
    Route::get('/', 'index')->name('lists');
    Route::post('/', 'create')->name('lists.create');
    Route::post('cart', 'fromCart')->name('lists.cart');
    Route::post('add', 'add')->name('lists.add');
    Route::get('choose', 'choose')->name('lists.choose');
    Route::post('choose', 'chosen');
    Route::get('{list}', 'show')->whereNumber('list')->name('lists.show');
    Route::put('{list}', 'update')->whereNumber('list')->name('lists.update');
    Route::delete('{list}', 'remove')->whereNumber('list')->name('lists.remove');
    Route::post('{list}/cart', 'toCart')->whereNumber('list')->name('lists.buy');
});
