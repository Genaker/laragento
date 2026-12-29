<?php

use App\Http\Controllers\AdminBalanceController;
use App\Http\Controllers\AdminCompanyController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminLoginController;
use App\Http\Controllers\AdminPriceController;
use App\Http\Middleware\AdminOnly;
use Illuminate\Support\Facades\Route;

// the panel with the lists of orders, invoices, customers and products, see config/admin.php
Route::prefix(config('admin.path'))->group(function () {
    Route::controller(AdminLoginController::class)->middleware(AdminOnly::class.':guest')->group(function () {
        Route::get('login', 'show')->name('admin.login');
        Route::post('login', 'login')->middleware('throttle:10,1');
        Route::post('logout', 'logout')->name('admin.logout');
    });
    if (in_array('customer-prices', config('enterprise.on'), true)) {
        Route::controller(AdminPriceController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('customer-prices', 'save')->name('admin.prices.save');
            Route::post('customer-prices/import', 'import')->name('admin.prices.import');
            Route::get('customer-prices/export', 'export')->name('admin.prices.export');
            Route::delete('customer-prices/{id}', 'remove')->whereNumber('id')->name('admin.prices.remove');
        });
        Route::controller(AdminCompanyController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('companies', 'create')->name('admin.companies.create');
            Route::put('companies/{id}', 'rename')->whereNumber('id')->name('admin.companies.rename');
            Route::delete('companies/{id}', 'remove')->whereNumber('id')->name('admin.companies.remove');
            Route::post('companies/{id}/customers', 'join')->whereNumber('id')->name('admin.companies.join');
            Route::put('customers/{customer}/company', 'assign')->whereNumber('customer')->name('admin.companies.assign');
        });
    }
    if (config('enterprise.on')) {
        Route::controller(AdminBalanceController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('gift-cards', 'create')->name('admin.gift-cards.create');
            Route::post('balances/{id}', 'change')->whereNumber('id')->name('admin.balances.change');
            Route::post('customers/{customer}/{kind}', 'customer')->whereNumber('customer')->whereIn('kind', ['store-credit', 'points'])->name('admin.balances.customer');
        });
    }
    Route::controller(AdminController::class)->middleware(AdminOnly::class)->group(function () {
        Route::get('/', 'home')->name('admin');
        Route::get('{name}', 'grid')->where('name', '[a-z-]+')->name('admin.grid');
        Route::get('{name}/data', 'data')->where('name', '[a-z-]+')->name('admin.data');
        Route::get('{name}/{id}', 'show')->where('name', '[a-z-]+')->whereNumber('id')->name('admin.show');
    });
});
