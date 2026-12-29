<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminLoginController;
use App\Http\Middleware\AdminOnly;
use Illuminate\Support\Facades\Route;

// the panel with the lists of orders, invoices, customers and products, see config/admin.php
Route::prefix(config('admin.path'))->group(function () {
    Route::controller(AdminLoginController::class)->middleware(AdminOnly::class.':guest')->group(function () {
        Route::get('login', 'show')->name('admin.login');
        Route::post('login', 'login')->middleware('throttle:10,1');
        Route::post('logout', 'logout')->name('admin.logout');
    });
    Route::controller(AdminController::class)->middleware(AdminOnly::class)->group(function () {
        Route::get('/', 'home')->name('admin');
        Route::get('{name}', 'grid')->where('name', '[a-z-]+')->name('admin.grid');
        Route::get('{name}/data', 'data')->where('name', '[a-z-]+')->name('admin.data');
        Route::get('{name}/{id}', 'show')->where('name', '[a-z-]+')->whereNumber('id')->name('admin.show');
    });
});
