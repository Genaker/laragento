<?php

use App\B2B\Http\AccountRequestController;
use App\B2B\Http\AdminAccountRequestController;
use App\B2B\Http\AdminBasketController;
use App\B2B\Http\AdminCatalogController;
use App\B2B\Http\AdminCompanyController;
use App\B2B\Http\AdminFileController;
use App\B2B\Http\AdminPriceController;
use App\B2B\Http\CompanyController;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;

// all pages of B2B; routes/web.php has only one line for them, before the address of any page
$isOn = fn (string ...$features) => (bool) array_intersect($features, config('enterprise.on'));

if ($isOn('approval')) {
    // in place of the usual registration: the form is a request, and an admin opens the account
    Route::controller(AccountRequestController::class)->prefix('customer')->group(function () {
        Route::get('create', 'show')->name('create');
        Route::post('create', 'send')->middleware(['throttle:20,1', 'captcha:register']);
    });
}

if ($isOn('customer-prices', 'customer-catalog')) {
    Route::middleware(SignedIn::class)->controller(CompanyController::class)->prefix('customer/company')->group(function () {
        Route::get('/', 'show')->name('company');
        Route::post('customers', 'add')->middleware('throttle:20,1')->name('company.add');
        Route::delete('customers/{customer}', 'remove')->whereNumber('customer')->name('company.remove');
        Route::get('customers/{customer}/orders/{number}', 'order')->whereNumber('customer')->name('company.order');
    });
}

if (config('admin.path') === '') {
    return;
}

Route::prefix(config('admin.path'))->group(function () use ($isOn) {
    if ($isOn('customer-prices')) {
        Route::controller(AdminPriceController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('customer-prices', 'save')->name('admin.prices.save');
            Route::delete('customer-prices/{id}', 'remove')->whereNumber('id')->name('admin.prices.remove');
        });
        Route::controller(AdminBasketController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('baskets', 'create')->name('admin.baskets.create');
            Route::put('baskets/{id}', 'rename')->whereNumber('id')->name('admin.baskets.rename');
            Route::delete('baskets/{id}', 'remove')->whereNumber('id')->name('admin.baskets.remove');
            Route::post('baskets/{id}/content', 'add')->whereNumber('id')->name('admin.baskets.add');
            Route::delete('baskets/{id}/{kind}/{one}', 'takeOut')->whereNumber(['id', 'one'])->whereIn('kind', ['products', 'categories'])->name('admin.baskets.out');
        });
    }
    if ($isOn('customer-catalog')) {
        Route::controller(AdminCatalogController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('customer-catalog', 'save')->name('admin.catalog.save');
            Route::delete('customer-catalog/{id}', 'remove')->whereNumber('id')->name('admin.catalog.remove');
        });
    }
    if ($isOn('approval')) {
        Route::controller(AdminAccountRequestController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('account-requests', 'create')->name('admin.requests.create');
            Route::post('account-requests/{id}/approve', 'approve')->whereNumber('id')->name('admin.requests.approve');
            Route::post('account-requests/{id}/reject', 'reject')->whereNumber('id')->name('admin.requests.reject');
        });
    }
    if ($isOn('customer-prices', 'customer-catalog')) {
        Route::controller(AdminCompanyController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('companies', 'create')->name('admin.companies.create');
            Route::put('companies/{id}', 'rename')->whereNumber('id')->name('admin.companies.rename');
            Route::delete('companies/{id}', 'remove')->whereNumber('id')->name('admin.companies.remove');
            Route::post('companies/{id}/customers', 'join')->whereNumber('id')->name('admin.companies.join');
            Route::put('companies/{id}/customers/{customer}', 'supervise')->whereNumber(['id', 'customer'])->name('admin.companies.supervise');
            Route::put('customers/{customer}/company', 'assign')->whereNumber('customer')->name('admin.companies.assign');
        });
        Route::controller(AdminFileController::class)->middleware(AdminOnly::class)->whereIn('name', array_keys(config('b2b.files')))->group(function () {
            Route::post('{name}/import', 'import')->name('admin.files.import');
            Route::get('{name}/export', 'export')->name('admin.files.export');
        });
    }
});
