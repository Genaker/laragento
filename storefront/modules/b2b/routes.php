<?php

use App\Features;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;
use Laragento\Api;
use Laragento\B2B\Companies;
use Laragento\B2B\Http\AccountRequestController;
use Laragento\B2B\Http\AdminAccountRequestController;
use Laragento\B2B\Http\AdminBasketController;
use Laragento\B2B\Http\AdminCatalogController;
use Laragento\B2B\Http\AdminCompanyController;
use Laragento\B2B\Http\AdminFileController;
use Laragento\B2B\Http\AdminPriceController;
use Laragento\B2B\Http\AdminQuoteRequestController;
use Laragento\B2B\Http\AdminUnitController;
use Laragento\B2B\Http\CompanyController;
use Laragento\B2B\Http\MatrixController;
use Laragento\B2B\Http\QuickOrderController;
use Laragento\B2B\Http\QuoteRequestController;

// all pages of B2B; routes/web.php has only one line for them, before the address of any page
$isOn = app(Features::class)->isOn(...);

if ($isOn('approval')) {
    // in place of the usual registration: the form is a request, and an admin opens the account
    Route::controller(AccountRequestController::class)->prefix('customer')->group(function () {
        Route::get('create', 'show')->name('create');
        Route::post('create', 'send')->middleware(['throttle:20,1,b2b-create', 'captcha:register']);
    });
}

if ($isOn(...Companies::FEATURES)) {
    Route::middleware(SignedIn::class)->controller(CompanyController::class)->prefix('customer/company')->group(function () use ($isOn) {
        Route::get('/', 'show')->name('company');
        Route::post('customers', 'add')->middleware('throttle:20,1,b2b-customers')->name('company.add');
        Route::delete('customers/{customer}', 'remove')->where('customer', Api::ID)->name('company.remove');
        Route::put('customers/{customer}', 'role')->where('customer', Api::ID)->name('company.role');
        Route::get('customers/{customer}/orders/{number}', 'order')->where('customer', Api::ID)->name('company.order');
        if ($isOn('order-approval')) {
            Route::post('customers/{customer}/orders/{number}/approve', 'approve')->where('customer', Api::ID)->name('company.approve');
            Route::post('customers/{customer}/orders/{number}/reject', 'reject')->where('customer', Api::ID)->name('company.reject');
        }
        if ($isOn('company-addresses')) {
            Route::post('addresses', 'addAddress')->name('company.addresses.add');
            Route::delete('addresses/{address}', 'removeAddress')->where('address', Api::ID)->name('company.addresses.remove');
        }
    });
}

if ($isOn('quick-order')) {
    Route::controller(QuickOrderController::class)->group(function () {
        Route::get('quick-order', 'show')->name('quick-order');
        Route::post('quick-order', 'add')->middleware('throttle:30,1,b2b-quick-order')->name('quick-order.add');
    });
}

if ($isOn('matrix')) {
    Route::post('matrix', [MatrixController::class, 'add'])->middleware('throttle:30,1,b2b-matrix')->name('matrix.add');
}

if ($isOn('quote-requests')) {
    Route::middleware(SignedIn::class)->controller(QuoteRequestController::class)->prefix('customer/quotes')->group(function () {
        Route::get('/', 'index')->name('quotes');
        Route::post('/', 'ask')->middleware('throttle:10,1,b2b-quotes')->name('quotes.ask');
        Route::get('{id}', 'show')->where('id', Api::ID)->name('quotes.show');
        Route::post('{id}/cart', 'buy')->where('id', Api::ID)->name('quotes.buy');
    });
}

if (config('admin.path') === '') {
    return;
}

Route::prefix(config('admin.path'))->group(function () use ($isOn) {
    if ($isOn('customer-prices')) {
        Route::controller(AdminPriceController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('customer-prices', 'save')->name('admin.prices.save');
            Route::delete('customer-prices/{id}', 'remove')->where('id', Api::ID)->name('admin.prices.remove');
        });
        Route::controller(AdminBasketController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('baskets', 'create')->name('admin.baskets.create');
            Route::put('baskets/{id}', 'rename')->where('id', Api::ID)->name('admin.baskets.rename');
            Route::delete('baskets/{id}', 'remove')->where('id', Api::ID)->name('admin.baskets.remove');
            Route::post('baskets/{id}/content', 'add')->where('id', Api::ID)->name('admin.baskets.add');
            Route::delete('baskets/{id}/{kind}/{one}', 'takeOut')->where(['id' => Api::ID, 'one' => Api::ID])->whereIn('kind', ['products', 'categories'])->name('admin.baskets.out');
        });
    }
    if ($isOn('customer-catalog')) {
        Route::controller(AdminCatalogController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('customer-catalog', 'save')->name('admin.catalog.save');
            Route::delete('customer-catalog/{id}', 'remove')->where('id', Api::ID)->name('admin.catalog.remove');
        });
    }
    if ($isOn('approval')) {
        Route::controller(AdminAccountRequestController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('account-requests', 'create')->name('admin.requests.create');
            Route::post('account-requests/{id}/approve', 'approve')->where('id', Api::ID)->name('admin.requests.approve');
            Route::post('account-requests/{id}/reject', 'reject')->where('id', Api::ID)->name('admin.requests.reject');
        });
    }
    if ($isOn('quote-requests')) {
        Route::controller(AdminQuoteRequestController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('quote-requests/{id}/answer', 'answer')->where('id', Api::ID)->name('admin.quotes.answer');
            Route::post('quote-requests/{id}/reject', 'reject')->where('id', Api::ID)->name('admin.quotes.reject');
        });
    }
    if ($isOn('units')) {
        Route::controller(AdminUnitController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('products/{product}/units', 'save')->where('product', Api::ID)->name('admin.units.save');
            Route::delete('products/{product}/units', 'remove')->where('product', Api::ID)->name('admin.units.remove');
        });
    }
    if ($isOn(...Companies::FEATURES)) {
        Route::controller(AdminCompanyController::class)->middleware(AdminOnly::class)->group(function () use ($isOn) {
            Route::post('companies', 'create')->name('admin.companies.create');
            Route::put('companies/{id}', 'rename')->where('id', Api::ID)->name('admin.companies.rename');
            Route::delete('companies/{id}', 'remove')->where('id', Api::ID)->name('admin.companies.remove');
            Route::post('companies/{id}/customers', 'join')->where('id', Api::ID)->name('admin.companies.join');
            Route::put('companies/{id}/customers/{customer}', 'role')->where(['id' => Api::ID, 'customer' => Api::ID])->name('admin.companies.role');
            Route::put('companies/{id}/rules', 'rules')->where('id', Api::ID)->name('admin.companies.rules');
            if ($isOn('company-methods')) {
                Route::put('companies/{id}/methods', 'methods')->where('id', Api::ID)->name('admin.companies.methods');
            }
            if ($isOn('customer-prices')) {
                Route::put('companies/{id}/prices-from', 'pricesFrom')->where('id', Api::ID)->name('admin.companies.prices-from');
            }
            if ($isOn('company-addresses')) {
                Route::post('companies/{id}/addresses', 'addAddress')->where('id', Api::ID)->name('admin.companies.addresses.add');
                Route::delete('companies/{id}/addresses/{address}', 'removeAddress')->where(['id' => Api::ID, 'address' => Api::ID])->name('admin.companies.addresses.remove');
            }
            Route::put('customers/{customer}/company', 'assign')->where('customer', Api::ID)->name('admin.companies.assign');
        });
    }
    if ($isOn('units', ...Companies::FEATURES)) {
        Route::controller(AdminFileController::class)->middleware(AdminOnly::class)->whereIn('name', array_keys(config('b2b.files')))->group(function () {
            Route::post('{name}/import', 'import')->name('admin.files.import');
            Route::get('{name}/export', 'export')->name('admin.files.export');
        });
    }
});
