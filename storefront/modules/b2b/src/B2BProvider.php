<?php

namespace Laragento\B2B;

use App\Events\PageAsked;
use App\Features;
use App\Slots;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\B2B\Admin\AccountRequestGrid;
use Laragento\B2B\Admin\BasketGrid;
use Laragento\B2B\Admin\CompanyGrid;
use Laragento\B2B\Admin\CustomerCatalogGrid;
use Laragento\B2B\Admin\CustomerPriceGrid;
use Laragento\B2B\Admin\QuoteRequestGrid;
use Laragento\B2B\Admin\UnitGrid;
use Laragento\B2B\Http\CountInUnits;
use Laragento\B2B\Http\Entrance;
use Laragento\Events\AddressesFound;
use Laragento\Events\CatalogFound;
use Laragento\Events\CustomerRegistering;
use Laragento\Events\DeliveryFound;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\PaymentsFound;
use Laragento\Events\TiersFound;
use Laragento\ShoppingLists\SharingAsked;

/**
 * B2B is a module of its own: companies with supervisors, prices and the catalog of customers, a store only for customers, accounts by request,
 * quick order, rules of companies for orders, requests for prices.
 * It is a package of Composer, genaker/laragento-b2b, with its own classes, routes, config, migrations, templates, translations and tests.
 * The store does not know about it: the module listens to events and fills slots. "composer remove genaker/laragento-b2b" takes it away.
 * What is off in STORE_ENTERPRISE does nothing.
 */
class B2BProvider extends ServiceProvider
{
    /** What can be switched on in STORE_ENTERPRISE */
    public const FEATURES = ['customer-prices', 'customer-catalog', 'quick-order', 'min-order', 'company-addresses', 'payment-terms', 'quote-requests', 'matrix',
        'po-number', 'delivery-date', 'company-methods', 'shared-lists', 'units', 'order-approval', 'login-only', 'approval'];

    /** One word for several; "login-only" and "approval" close the store and "order-approval" stops orders, so they are always written apart */
    public const GROUPS = [
        'b2b' => ['customer-prices', 'customer-catalog', 'quick-order', 'min-order', 'company-addresses', 'payment-terms', 'quote-requests',
            'matrix', 'po-number', 'delivery-date', 'company-methods', 'shopping-lists', 'shared-lists', 'units'],
        // what is offered is a price of the customer
        'quote-requests' => ['customer-prices', 'quote-requests'],
        'shared-lists' => ['shopping-lists', 'shared-lists'],
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/b2b.php', 'b2b');
        config([
            'enterprise.features' => array_values(array_unique([...config('enterprise.features'), ...self::FEATURES])),
            'enterprise.groups' => config('enterprise.groups') + self::GROUPS,
            'store.module_namespaces' => array_values(array_unique([...config('store.module_namespaces', []), 'Laragento\\B2B\\', 'Laragento\\B2B\\Http\\'])),
        ]);
        foreach ([Buyer::class, Companies::class, CustomerPrices::class, CustomerCatalog::class, AccountRequests::class] as $class) {
            $this->app->scoped($class);
        }
        if ($this->isOn('payment-terms')) {
            config(['payments.on' => array_values(array_unique([...config('payments.on'), PurchaseOrder::CODE])), 'payments.methods.'.PurchaseOrder::CODE => ['class' => PurchaseOrder::class, 'title' => 'Pay later by invoice']]);
        }
    }

    /** What listens to the events of the store: features (one of them is enough), the event, the class, its method. Listeners are called in this order */
    protected const LISTENERS = [
        [['customer-prices'], TiersFound::class, CustomerPrices::class, 'found'],
        [['customer-catalog'], CatalogFound::class, CustomerCatalog::class, 'found'],
        [Companies::FEATURES, OrderPlacing::class, Companies::class, 'placing'],
        [Companies::FEATURES, OrderPlaced::class, Companies::class, 'placed'],
        // before the other listeners of a new order: what they do must not let an order go without approval
        [['order-approval'], OrderPlaced::class, OrderApprovals::class, 'placed'],
        [['units'], TiersFound::class, Units::class, 'found'],
        [['units'], OrderPlaced::class, Units::class, 'placed'],
        [['shared-lists'], SharingAsked::class, Companies::class, 'sharing'],
        [['po-number', 'delivery-date'], OrderPlacing::class, OrderDetails::class, 'placing'],
        [['po-number', 'delivery-date'], OrderPlaced::class, OrderDetails::class, 'placed'],
        [['company-methods'], PaymentsFound::class, CompanyMethods::class, 'paymentsFound'],
        [['company-methods'], DeliveryFound::class, CompanyMethods::class, 'deliveryFound'],
        [['min-order'], OrderPlacing::class, MinimumOrder::class, 'placing'],
        [['company-addresses'], AddressesFound::class, CompanyAddresses::class, 'found'],
        [['payment-terms'], PaymentsFound::class, PaymentTerms::class, 'found'],
        [['payment-terms'], OrderPlacing::class, PaymentTerms::class, 'placing'],
        [['payment-terms'], OrderPlaced::class, PaymentTerms::class, 'placed'],
        [['order-approval'], OrderPlacing::class, OrderApprovals::class, 'placing'],
        [['login-only'], CatalogFound::class, LoginOnly::class, 'found'],
        [['approval'], CustomerRegistering::class, AccountRequests::class, 'registering'],
    ];

    /** What is put into the slots of the pages: features, the slot, the template */
    protected const SLOTS = [
        [['customer-prices', 'customer-catalog'], 'admin.product', 'b2b.product'],
        [Companies::FEATURES, 'account.menu', 'b2b.company-menu'],
        [Companies::FEATURES, 'admin.customer', 'b2b.customer'],
        [['quick-order'], 'account.menu', 'b2b.quick-order-menu'],
        [['units'], 'product.form', 'b2b.unit'],
        [['units'], 'cart.item', 'b2b.cart-unit'],
        [['units'], 'admin.product', 'b2b.units'],
        [['matrix'], 'product.buttons', 'b2b.matrix'],
        [['po-number', 'delivery-date'], 'checkout.payment', 'b2b.order-details-form'],
        [['po-number', 'delivery-date'], 'account.order', 'b2b.order-details'],
        [['po-number', 'delivery-date'], 'admin.order', 'b2b.order-details'],
        [['min-order'], 'cart.totals', 'b2b.min-order'],
        [['payment-terms'], 'account.order', 'b2b.due'],
        [['payment-terms'], 'admin.order', 'b2b.admin-due'],
        [['order-approval'], 'checkout.button', 'b2b.approval-note'],
        [['order-approval'], 'account.order', 'b2b.approval'],
        [['order-approval'], 'admin.order', 'b2b.approval'],
        [['quote-requests'], 'account.menu', 'b2b.quotes-menu'],
        [['quote-requests'], 'cart.bottom', 'b2b.ask'],
    ];

    /** The tables of the admin panel: features, the tables */
    protected const GRIDS = [
        [['customer-prices'], ['companies' => CompanyGrid::class, 'baskets' => BasketGrid::class, 'customer-prices' => CustomerPriceGrid::class]],
        [['customer-catalog'], ['companies' => CompanyGrid::class, 'customer-catalog' => CustomerCatalogGrid::class]],
        [Companies::FEATURES, ['companies' => CompanyGrid::class]],
        [['units'], ['units' => UnitGrid::class]],
        [['quote-requests'], ['quote-requests' => QuoteRequestGrid::class]],
        [['approval'], ['account-requests' => AccountRequestGrid::class]],
    ];

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        // after the folders of the theme: a theme can have its own b2b/company.blade.php
        View::addLocation(__DIR__.'/../views');
        // after the routes of the store: "approval" has its own page instead of the registration
        $this->app->booted(function () {
            if (! $this->app->routesAreCached()) {
                Route::middleware('web')->group(__DIR__.'/../routes.php');
                Route::getRoutes()->refreshNameLookups();
                Route::getRoutes()->refreshActionLookups();
            }
        });
        Event::listen(PageAsked::class, fn (PageAsked $asked) => $this->app->make(Entrance::class)->asked($asked));
        foreach (self::LISTENERS as [$features, $event, $class, $method]) {
            $this->isOn(...$features) && Event::listen($event, fn ($happened) => $this->app->make($class)->$method($happened));
        }
        $slots = $this->app->make(Slots::class);
        foreach (self::SLOTS as [$features, $slot, $view]) {
            $this->isOn(...$features) && $slots->add($slot, $view);
        }
        foreach (self::GRIDS as [$features, $grids]) {
            $this->isOn(...$features) && config(['admin.grids' => config('admin.grids') + $grids]);
        }
        if ($this->isOn('units', ...Companies::FEATURES)) {
            $this->commands([ImportList::class]);
        }
        if ($this->isOn('units')) {
            $this->callAfterResolving(Kernel::class, fn (Kernel $kernel) => $kernel->appendMiddlewareToGroup('web', CountInUnits::class));
        }
    }

    protected function isOn(string ...$features): bool
    {
        return $this->app->make(Features::class)->isOn(...$features);
    }
}
