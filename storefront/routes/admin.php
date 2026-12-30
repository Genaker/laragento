<?php

use App\Features;
use App\Http\Controllers\AdminBalanceController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminLoginController;
use App\Http\Controllers\AdminOrderController;
use App\Http\Middleware\AdminOnly;
use Illuminate\Support\Facades\Route;

// the panel with the lists of orders, invoices, customers and products, see config/admin.php
Route::prefix(config('admin.path'))->group(function () {
    Route::controller(AdminLoginController::class)->middleware(AdminOnly::class.':guest')->group(function () {
        Route::get('login', 'show')->name('admin.login');
        Route::post('login', 'login')->middleware('throttle:10,1,admin-login');
        Route::post('logout', 'logout')->name('admin.logout');
    });
    if (app(Features::class)->all()) {
        Route::controller(AdminBalanceController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('gift-cards', 'create')->name('admin.gift-cards.create');
            Route::post('balances/{id}', 'change')->whereNumber('id')->name('admin.balances.change');
            Route::post('customers/{customer}/{kind}', 'customer')->whereNumber('customer')->whereIn('kind', ['store-credit', 'points'])->name('admin.balances.customer');
        });
    }
    Route::controller(AdminOrderController::class)->middleware(AdminOnly::class)->prefix('orders/{id}')->whereNumber('id')->group(function () {
        foreach (['comment', 'hold', 'release', 'cancel', 'paid'] as $action) {
            Route::post($action, $action)->name("admin.orders.{$action}");
        }
    });
    Route::controller(AdminController::class)->middleware(AdminOnly::class)->group(function () {
        Route::get('/', 'home')->name('admin');
        Route::get('{name}', 'grid')->where('name', '[a-z-]+')->name('admin.grid');
        Route::get('{name}/data', 'data')->where('name', '[a-z-]+')->name('admin.data');
        Route::get('{name}/{id}', 'show')->where('name', '[a-z-]+')->whereNumber('id')->name('admin.show');
    });
});
