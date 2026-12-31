<?php

use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;
use Laragento\Api;
use Laragento\ShoppingLists\ShoppingListController;

Route::middleware(['web', SignedIn::class])->controller(ShoppingListController::class)->prefix('customer/lists')->group(function () {
    Route::get('/', 'index')->name('lists');
    Route::post('/', 'create')->name('lists.create');
    Route::post('cart', 'fromCart')->name('lists.cart');
    Route::post('add', 'add')->name('lists.add');
    Route::get('choose', 'choose')->name('lists.choose');
    Route::post('choose', 'chosen');
    Route::get('{list}', 'show')->where('list', Api::ID)->name('lists.show');
    Route::put('{list}', 'update')->where('list', Api::ID)->name('lists.update');
    Route::delete('{list}', 'remove')->where('list', Api::ID)->name('lists.remove');
    Route::post('{list}/cart', 'toCart')->where('list', Api::ID)->name('lists.buy');
});
