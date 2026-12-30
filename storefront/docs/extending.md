# Extending the store

For developers who build a shop on Laravel Storefront. Everything here is done without editing a file of the store or of Laragento, so an
update does not take your work away.

- [Which way to take](#which-way-to-take)
- [Where your code is](#where-your-code-is)
- [A module, step by step](#a-module-step-by-step)
- [Templates: themes and slots](#templates-themes-and-slots)
- [Events](#events)
- [Replace a class](#replace-a-class)
- [Use the modules of Laragento](#use-the-modules-of-laragento)
- [Pages, API and commands](#pages-api-and-commands)
- [A way to pay](#a-way-to-pay)
- [A search engine](#a-search-engine)
- [Cache](#cache)
- [Tests](#tests)
- [When something does not work](#when-something-does-not-work)

## Which way to take

Take the first one that is enough. The higher it is in the table, the less an update can touch it.

| You want to | Way | In Magento it is |
|---|---|---|
| Change a key, a price of delivery, a color | `.env`, `config`, `theme.css` | `system.xml` |
| Add something to a page | [Slot](#templates-themes-and-slots) | A block in a layout XML |
| Do something after an order, change prices, refuse | [Event](#events) | `events.xml`, an observer |
| Change a template | [Theme](#templates-themes-and-slots) | A theme with a parent |
| Change what a function does | [Your class instead](#replace-a-class) | A plugin or a `preference` in `di.xml` |
| Add a page, an address of the API, a command | [Usual Laravel](#pages-api-and-commands) | A controller, `webapi.xml`, `bin/magento` |

## Where your code is

| | |
|---|---|
| `app/Providers/AppServiceProvider.php` | A few lines for one shop. It is the last provider, so what is written there wins |
| `overrides/` | Your versions of classes |
| `themes/my-shop/` | Your look |
| A package | A module that several shops use, installed with Composer |

Everything of Laravel works: providers, the container, events, queues, migrations, commands.

## A module, step by step

A module is a usual Laravel package. This one adds the delivery "Pick up in the shop", a note on the page of a product and a page with the
address. All of it is in [`examples/pickup`](../examples/pickup), and the tests of the store run it.

```
packages/pickup/
├── composer.json          the name, and the provider in extra.laravel.providers
├── config/pickup.php      settings with defaults from .env
├── lang/de.json           translations
├── routes/web.php         the page /pickup
├── src/PickupProvider.php what the module has
├── src/AddPickup.php      a listener: one more way of delivery
├── src/TellTheShop.php    a listener: after an order
└── views/                 page.blade.php, note.blade.php
```

**1. Install it.** Copy the example, tell Composer about the folder and require it. Laravel finds the provider itself.

```
mkdir -p packages && cp -r examples/pickup packages/pickup
composer config repositories.pickup path packages/pickup
composer require my-shop/pickup:@dev
```

**2. The provider** says what the module has:

```php
class PickupProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/pickup.php', 'pickup');
    }

    public function boot(Slots $slots): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../views', 'pickup');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        $slots->add('product.price', 'pickup::note');
        Event::listen(DeliveryFound::class, AddPickup::class);
        Event::listen(OrderPlaced::class, TellTheShop::class);
    }
}
```

**3. A listener** changes what the store has found:

```php
class AddPickup
{
    public const TITLE = 'Pick up in the shop';

    public function handle(DeliveryFound $found): void
    {
        $found->methods['pickup_shop'] = ['code' => 'pickup_shop', 'title' => self::TITLE, 'price' => (float) config('pickup.price')];
    }
}
```

The new way is at the checkout, in the API and in the order of Magento.

**4. A page.** `@extends('layout')` gives it the header and the footer of the shop:

```php
Route::view('pickup', 'pickup::page')->middleware('web')->name('pickup');
```

A theme can change the templates of a module too: `themes/my-shop/views/vendor/pickup/note.blade.php`.

## Templates: themes and slots

A **theme** is a folder in `themes/`, and `STORE_THEME` in `.env` is its name. It has only the files that are different, the others are taken
from `themes/laragento`. See [Themes](../README.md#themes).

A **slot** is a place in a template for your content, so the template does not have to be copied. The list of slots is in the
[README](../README.md#slots). Fill one with a file of the theme:

```blade
{{-- themes/my-shop/views/slots/product/price.blade.php --}}
<p>Or 3 payments of @money($product['price'] / 3)</p>
```

or from a provider, with a view or a function. Several can be in one slot, and each has the variables of the template around:

```php
app(Slots::class)->add('product.price', 'pickup::note');
app(Slots::class)->add('product.price', fn (array $variables) => '<p>'.e($variables['product']['sku']).'</p>');   // HTML: use e() for a text
```

## Events

Listen in `boot()` of a provider. The classes are in `Laragento\Events`, and the API sends the same events as the pages.

**Before.** A `ModuleException` refuses, and the customer sees its text:

| Event | It has |
|---|---|
| `ProductAdding` | `cart`, `product` (ID), `qty`, `choice` (size, color), `options` |
| `OrderPlacing` | `cart`, `email`, `address`, `billing`, `payment`, `delivery`, `total`, `credits` (what a listener of `TotalsCounted` has given), `subtotal` (of the products, counted now, in the base currency) |
| `CustomerRegistering` | `email`, `firstName`, `lastName`, `store` |

**Found.** Change the first property, the store goes on with yours:

| Event | You can change | It also has |
|---|---|---|
| `PricesFound` | `prices`: ID => price in the base currency | `group`, `store` |
| `CatalogFound` | `hiddenProducts`, `hiddenCategories`, with `hideProducts([ID])`, `hideCategories([ID])`. It is not in lists, search, the menu and the sitemap, and cannot be bought | `products`, `categories` (IDs that are asked for), `store`, `website` |
| `TiersFound` | `rows`, with `add($product, $qty, $price)` or `add($product, $qty, percent: 10)`: a price from a quantity, the lowest one wins | `ids`, `group`, `website` |
| `TotalsCounted` | `credits`: code => `label`, `amount`; money that the shop owes, such as a gift card, pays a part of the total | `cart`, `total` |
| `App\Events\SitemapAsked` (of the store) | `parts`: a name of your own part of `sitemap.xml`; `urls`: its addresses when `part` is yours | `store`, `part` |
| `DeliveryFound` | `methods`: code => `code`, `title`, `price`, and `price_text` to show a text in place of the price | `cart` (the sums and lines), `address`, `store` |
| `AddressesFound` | `addresses`: what a customer chooses from at the checkout, each with an `id` and the fields | `customer` |
| `PaymentsFound` | `methods`: code => `code`, `title`, `text`, `fields` | `store`, `currency` |

**After.** It is done:

| Event | It has |
|---|---|
| `ProductAdded`, `CartUpdated` | `cart`, `product`, `qty`; after `CartUpdated` with 0 the product is not in the cart any more |
| `CouponChanged` | `cart`, `code`, or null when it was taken off |
| `OrderPlaced`, `OrderCanceled` | `number`, `store` |
| `OrderPaid` | `number`, `store`, `method` |
| `CustomerRegistered`, `CustomerLoggedIn`, `CustomerChanged` | `customer` |
| `WishlistAdded` | `customer`, `product`, `qty` |
| `NewsletterChanged` | `email`, `isSubscribed`, `store` |
| `ReviewAdded` | `review`, `product`, `store` |

```php
Event::listen(function (OrderPlacing $order) {
    if ($order->total > 5000) {
        throw new ModuleException('Call us to order for such a sum');
    }
});
```

- Something slow, such as a CRM, goes to the queue: `class SendToCrm implements ShouldQueue`.
- A field that you have added to the checkout with a slot is in `request('my_field')` of the listener.
- An order that is made in Magento itself, for example in the admin panel, sends nothing here.

## Replace a class

Your class **extends** the original and has only the functions that are different. `parent::` calls the original, so one function does the work of
a `before`, `after` or `around` plugin.

```
php artisan laragento:override Prices
```

```php
// overrides/Laragento/Modules/Prices.php
namespace Overrides\Laragento\Modules;

use Laragento\Modules\Prices as Original;

class Prices extends Original
{
    public function many(array $ids, int $group = 0, float|array $qty = 1, int|string|null $store = null): array
    {
        $prices = parent::many($ids, $group, $qty, $store);

        return array_map(fn (float $price) => floor($price) + 0.99, $prices);
    }
}
```

`Original` is only a short name in this file. The rest of the code still asks for `Laragento\Modules\Prices` and gets yours: on the pages, in the
cart, in orders and in the API.

Three ways to say that your class is used:

| Way | For |
|---|---|
| A file in `overrides/` with the path of the original | One shop. Nothing else is needed |
| `config/overrides.php`: `Prices::class => MyShop\Prices::class` | A class in any other folder |
| `$this->app->singleton(Prices::class, MyPrices::class)` in `register()` of a provider | A package |

If one class is replaced twice, the last line of this list wins: a package, the folder `overrides/`, `config/overrides.php`,
`AppServiceProvider`. `php artisan laragento:override` shows what the folder and the configuration replace.

**What can be replaced:** modules (`Laragento\Modules\*`), controllers, `App\Shop`, `App\Pages\*` and the other classes that the container
makes. Their inner functions are `protected`, so you can change a small step and not the whole function. Models are not replaced this way.

**Another class in the constructor.** Give the parent what it needs:

```php
use Laragento\Modules\{Customers, Orders};

class LoginController extends Original
{
    public function __construct(Shop $shop, Customers $customers, private Orders $orders)
    {
        parent::__construct($shop, $customers);
    }
}
```

A module has no constructor of its own, so there it is only `public function __construct(private Stock $stock) {}`. Two modules must not ask for each
other in constructors: take the second one with `Stock::make()` inside a function.

A module is one object for the whole request. Do not keep a customer or a cart in its properties.

## Use the modules of Laragento

They know the rules of Magento, so you do not have to read its tables. In a class that the container makes, ask in the constructor; in all
other places use `make()`:

```php
public function __construct(private Prices $prices, private Stock $stock) {}

$this->prices->final('24-MB01');         // 34.0
Stock::make()->available('24-MB01');     // 100.0
```

The list with examples is in the [README of Laragento](https://github.com/Genaker/laragento#logic-of-magento-without-magento).

## Pages, API and commands

Routes of a package or of `AppServiceProvider` come before the last route of the store, which looks for products, categories and pages:

```php
Route::middleware('web')->get('sizes', SizesController::class);          // a page
Route::middleware('api')->prefix('api')->get('sizes', SizesApi::class);  // the API
```

`App\Shop` knows who is there: `$shop->customer()`, `$shop->group()`, `$shop->store()`. The middleware `App\Http\Middleware\SignedIn` lets in only
customers who have logged in. Commands, migrations and scheduled tasks are the ones of Laravel.

## Tables of your own

Laragento adds nothing to the database of Magento. For something that Magento does not have, make a usual migration of Laravel:

```php
Schema::create('my_shop_gift_cards', function (Blueprint $table) {
    $table->id();
    $table->string('code')->unique();
    $table->decimal('balance', 20, 4);
    $table->unsignedInteger('order_id')->nullable()->index();   // sales_order.entity_id
});
```

- `php artisan migrate --path=...` runs only your files. It also makes the table `migrations` in the same database.
- Give the names a prefix of your own. `setup:upgrade` of Magento deletes only tables that its own modules have declared.
- In the same database a table can be joined with orders and customers and changed in one transaction with them. A separate database is
  a second connection in `config/database.php`.
- The admin panel does not know these tables: a page for them is yours, in Laravel or as a module of Magento.

## A way to pay

An online payment is a class that extends `Laragento\Payments\Gateway` with `start()`, `check()`, `notice()` and `refund()`. A payment that comes
later extends `Manual`:

```php
class CompanyInvoice extends Manual
{
    public function code(): string
    {
        return 'companyinvoice';
    }

    public function fields(): array
    {
        return ['number' => ['label' => 'Number of your order']];
    }

    public function read(array $details): array
    {
        $number = trim((string) ($details['number'] ?? ''));
        if ($number === '') {
            throw new ModuleException('Write the number of your order');
        }

        // the columns of sales_order_payment, and what everybody may see
        return ['row' => ['po_number' => $number], 'about' => ['number' => $number]];
    }
}
```

Put it into `methods` of `config/payments.php` and switch it on with `PAYMENTS=stripe,companyinvoice`. A package does it in `register()`:
`config(['payments.methods.companyinvoice' => ['class' => CompanyInvoice::class, 'title' => 'Invoice']]);`

With Claude Code the skill `laragento-payment` of the Laragento repository writes a new gateway with its tests.

## A search engine

A class with the interface `Laragento\Search\SearchEngine` (`isReady()`, `ids()`, `products()`). It is asked first:

```php
Search::make()->using(new MyEngine);
```

## Cache

- Pages of products and categories are the same for everybody. Do not write a name, a cart or a personal price into their templates and slots.
- `PricesFound`, `TiersFound` and `CatalogFound` may look only at the group of the customer and the store. For one customer there are `customer-prices` and
  `customer-catalog` in `STORE_ENTERPRISE`, which keep these pages out of the cache.
- Keep your own data with the tags of Magento, and it is forgotten when Magento changes the product:

```php
$sizes = Cache::make()->remember(Cache::DATA, "sizes.{$id}", fn () => $this->read($id), ["cat_p_{$id}"]);
```

- After a change of prices or templates: `php artisan laragento:cache:clean`.

## Tests

The tests are usual feature tests of Laravel on the database of a test shop, and nothing stays there after a test. Extend `Tests\TestCase`:

```php
public function test_the_note(): void
{
    $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Pick it up at');
}
```

[`tests/Feature/ModuleTest.php`](../tests/Feature/ModuleTest.php) tests the module from this page, with an order.

## When something does not work

| | |
|---|---|
| Nothing has changed on the page | `php artisan laragento:cache:clean`, and `php artisan optimize:clear` if you use `optimize` or `config:cache` |
| Your class is not used | `php artisan laragento:override` shows the list. Is the object made with `new`? Then the container does not know about it |
| "... has to be a class that extends ..." | The namespace does not match the path in `overrides/`, or `extends` is missing |
| A new class is not found | `composer dump-autoload` |
| The page of your module is "404 Not Found" | `php artisan route:list --path=pickup`; after `route:cache` run it again |
| The way to pay is not shown | Its code has to be in `PAYMENTS`, and all its keys have to be set |
