<?php

use App\B2B\Companies;
use App\B2B\Http\AccountRequestController;
use App\B2B\Http\AdminAccountRequestController;
use App\B2B\Http\AdminBasketController;
use App\B2B\Http\AdminCatalogController;
use App\B2B\Http\AdminCompanyController;
use App\B2B\Http\AdminFileController;
use App\B2B\Http\AdminPriceController;
use App\B2B\Http\AdminQuoteRequestController;
use App\B2B\Http\AdminUnitController;
use App\B2B\Http\CompanyController;
use App\B2B\Http\MatrixController;
use App\B2B\Http\QuickOrderController;
use App\B2B\Http\QuoteRequestController;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\SignedIn;
use Illuminate\Support\Facades\Route;

// all pages of B2B; routes/web.php has only one line for them, before the address of any page
$isOn = fn (string ...$features) => (bool) array_intersect($features, config('enterprise.on'));

if ($isOn('approval')) {
    // in place of the usual registration: the form is a request, and an admin opens the account
    Route::controller(AccountRequestController::class)->prefix('customer')->group(function () {
        Route::get('create', 'show')->name('create');
        Route::post('create', 'send')->middleware(['throttle:20,1,b2b-create', 'captcha:register']);
    });
}

if ($isOn(...Companies::FEATURES)) {
    Route::middleware(SignedIn::class)->controller(CompanyController::class)->prefix('customer/company')->group(function () {
        Route::get('/', 'show')->name('company');
        Route::post('customers', 'add')->middleware('throttle:20,1,b2b-customers')->name('company.add');
        Route::delete('customers/{customer}', 'remove')->whereNumber('customer')->name('company.remove');
        Route::put('customers/{customer}', 'role')->whereNumber('customer')->name('company.role');
        Route::get('customers/{customer}/orders/{number}', 'order')->whereNumber('customer')->name('company.order');
        if (in_array('order-approval', config('enterprise.on'), true)) {
            Route::post('customers/{customer}/orders/{number}/approve', 'approve')->whereNumber('customer')->name('company.approve');
            Route::post('customers/{customer}/orders/{number}/reject', 'reject')->whereNumber('customer')->name('company.reject');
        }
        if (in_array('company-addresses', config('enterprise.on'), true)) {
            Route::post('addresses', 'addAddress')->name('company.addresses.add');
            Route::delete('addresses/{address}', 'removeAddress')->whereNumber('address')->name('company.addresses.remove');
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
        Route::get('{id}', 'show')->whereNumber('id')->name('quotes.show');
        Route::post('{id}/cart', 'buy')->whereNumber('id')->name('quotes.buy');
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
    if ($isOn('quote-requests')) {
        Route::controller(AdminQuoteRequestController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('quote-requests/{id}/answer', 'answer')->whereNumber('id')->name('admin.quotes.answer');
            Route::post('quote-requests/{id}/reject', 'reject')->whereNumber('id')->name('admin.quotes.reject');
        });
    }
    if ($isOn('units')) {
        Route::controller(AdminUnitController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('products/{product}/units', 'save')->whereNumber('product')->name('admin.units.save');
            Route::delete('products/{product}/units', 'remove')->whereNumber('product')->name('admin.units.remove');
        });
    }
    if ($isOn(...Companies::FEATURES)) {
        Route::controller(AdminCompanyController::class)->middleware(AdminOnly::class)->group(function () {
            Route::post('companies', 'create')->name('admin.companies.create');
            Route::put('companies/{id}', 'rename')->whereNumber('id')->name('admin.companies.rename');
            Route::delete('companies/{id}', 'remove')->whereNumber('id')->name('admin.companies.remove');
            Route::post('companies/{id}/customers', 'join')->whereNumber('id')->name('admin.companies.join');
            Route::put('companies/{id}/customers/{customer}', 'role')->whereNumber(['id', 'customer'])->name('admin.companies.role');
            Route::put('companies/{id}/rules', 'rules')->whereNumber('id')->name('admin.companies.rules');
            if (in_array('company-methods', config('enterprise.on'), true)) {
                Route::put('companies/{id}/methods', 'methods')->whereNumber('id')->name('admin.companies.methods');
            }
            if (in_array('customer-prices', config('enterprise.on'), true)) {
                Route::put('companies/{id}/prices-from', 'pricesFrom')->whereNumber('id')->name('admin.companies.prices-from');
            }
            if (in_array('company-addresses', config('enterprise.on'), true)) {
                Route::post('companies/{id}/addresses', 'addAddress')->whereNumber('id')->name('admin.companies.addresses.add');
                Route::delete('companies/{id}/addresses/{address}', 'removeAddress')->whereNumber(['id', 'address'])->name('admin.companies.addresses.remove');
            }
            Route::put('customers/{customer}/company', 'assign')->whereNumber('customer')->name('admin.companies.assign');
        });
    }
    if ($isOn('units', ...Companies::FEATURES)) {
        Route::controller(AdminFileController::class)->middleware(AdminOnly::class)->whereIn('name', array_keys(config('b2b.files')))->group(function () {
            Route::post('{name}/import', 'import')->name('admin.files.import');
            Route::get('{name}/export', 'export')->name('admin.files.export');
        });
    }
});
