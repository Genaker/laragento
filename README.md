# Laragento Laravel Magento Microservices

[![Tests](https://github.com/Genaker/laragento/actions/workflows/tests.yml/badge.svg)](https://github.com/Genaker/laragento/actions/workflows/tests.yml)

**The models: PHP 8.1 and newer, Laravel's database library 10 to 13, Magento 2 on MySQL or PostgreSQL.**
**The application: Laravel 12 and 13, PHP 8.3 and newer.**

Magento 2 has legacy code based on abandoned **Zend Framework 1** with really ugly ORM on top of outdated **Zend_DB**. Zend_DB is not even in the latest version. 

This repo is a collection of Model classes that allows you to get data directly from a Magento 2 database using modern **ORM**.

<img src="https://raw.githubusercontent.com/Genaker/laragento/main/LaragentoMgentoLaravel.png" alt="LaraGento">

Laragento is a collection of PHP classes built on top of **Eloquent ORM** (from **Laravel** framework), that provides a fluent interface to connect and get data directly from a Magento database.

You can use legacy Magento 2 as the backend (administration panel), and any other PHP app  (Symfony/Laravel/Lumen/Vanilla.PHP etc.) and query that data (as a Model layer). It's easier to use Laragento with Laravel, but you're free to use it with any PHP project using Composer.

```
composer require genaker/laragento
```
```
Laragento\DB::connectMagento('/var/www/magento');

$orders = Laragento\Models\SalesOrder::with('sales_order_items')->where('status', 'pending')->limit(10)->get();
```

Contents: [What is new in version 2](#what-is-new-in-version-2) · [MySQL and PostgreSQL](#mysql-and-postgresql) ·
[Install](#install-laragento) · [Short names](#short-names) · [Attributes](#attributes-by-their-codes) · [Versions and conflicts](#versions-and-conflicts-in-composer) ·
[Inside Magento](#integration-with-magento-2-framework) · [Laravel application](#a-full-laravel-app-on-top-of-the-model-library)

# What is new in version 2

| | 1.0 (2021) | 2.0 |
|---|---|---|
| Laravel's database library | 8 | 10, 11, 12, 13 |
| PHP | 7.3 and newer | 8.1 and newer |
| Database | MySQL | MySQL and PostgreSQL |
| Relations between the models | 240 looked for columns that do not exist | all 745 work |
| Tables with a primary key of several columns | could not be saved or deleted | `save()` and `delete()` work |
| Settings of the database | written by hand | `DB::connectMagento()` reads `app/etc/env.php` |
| Inside Magento | a second connection | the open connection of Magento, with its transactions |
| Tests | none | on every change, with both databases and in real shops |
| In the repository | the models | also a storefront and a product import, as a Laravel application |

**Upgrade from 1.0:** `composer require genaker/laragento:^2.0`. The names of the models are the same. Look at these places:

- Password hashes are not in the JSON of a model any more.
- `DB::connect()` uses `utf8mb4`, before it was `utf8`.
- `DB::getMageConfig()` is a static method now.

# MySQL and PostgreSQL

The same models work with both, you do not change your code. Magento itself runs on PostgreSQL with
[PostGento](https://github.com/Genaker/postgento).

- Inside a shop there is nothing to set: `DB::connectMagento()` sees in `app/etc/env.php` which database it is.
- In a Laravel project write `DB_CONNECTION=pgsql` and `DB_PORT=5432`.
- In any other script give `'driver' => 'pgsql'` to `DB::connect()`.
- The import works with both too: `upsert()` is `ON DUPLICATE KEY UPDATE` in MySQL and `ON CONFLICT` in PostgreSQL.

SQL that you write yourself, as in `DB::raw()` or `whereRaw()`, must fit your database. For example, MySQL's `IFNULL()` and
`GROUP_CONCAT()` do not exist in PostgreSQL; `COALESCE()` works in both.

All tests run with MySQL 8.4 and PostgreSQL 18, and inside of Magento 2.4.7, 2.4.8, 2.4.9 and PostGento. Magento 2.4.6 and older are not tested any more.

# A Full Laravel App on Top of the Model Library

This repo is now also a runnable Laravel 13 application built on the model
library above -- the same benchmark family as
[GoGento](https://github.com/Genaker/GoGento) and
[gogento-rust](https://github.com/Genaker/RustGento), this time in Laravel:
a Magmi-style bulk CSV importer using Eloquent's own bulk `insert()`/
`upsert()`, and a small storefront (home/category/product pages) reading
through the Eloquent models. Both point at a real Magento 2 database --
there's no synthetic schema here, no migrations to run, and no seed data
to generate; every laragento model already maps directly onto the tables
a real Magento install already has.

## Configuration

Copy `.env.example` to `.env` and point the `DB_*` variables at a real
Magento 2 database:

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=magento
DB_USERNAME=magento
DB_PASSWORD=magento
```

For a shop on PostgreSQL use `DB_CONNECTION=pgsql` and `DB_PORT=5432`.

`SESSION_DRIVER`, `CACHE_STORE`, and `QUEUE_CONNECTION` default to
`file`/`file`/`sync` rather than Laravel's usual `database` -- this app
never runs `php artisan migrate` against the Magento database (there are
no migrations in `database/migrations/` at all, deliberately), so nothing
here can create a `sessions`/`cache`/`jobs` table alongside Magento's own
360-ish tables. Don't add migrations for this app's own concerns without
also reconsidering that choice.

## Magmi-Style Bulk Import

```bash
php artisan magmi:import path/to/products.csv --batch-size=500
```

`app/Console/Commands/ImportProducts.php`: parses a CSV (the same
`sku,name,meta_title,url_key,description,short_description,color,size,status,price,weight,special_price,special_from_date,special_to_date`
shape the GoGento/gogento-rust benchmark uses), resolves SKUs against
`catalog_product_entity`, bulk-inserts new entities, buckets
attribute values by EAV `backend_type`, and batch-upserts each of the 5
`catalog_product_entity_*` value tables via `DB::table(...)->upsert(...)`
-- the query builder's own `INSERT ... ON DUPLICATE KEY UPDATE`, not a
hand-written SQL string. Never a per-row `Model::save()`; see this
project's own `bench/php_magento_model_import_bench.php` (in the
gogento-rust repo) for what that costs by comparison.

- SKUs are compared without regard to letter case, as in Magento: `abc-1`
  updates the product `ABC-1`.
- A product that is in the file twice is created once; the last value wins.
- An empty cell leaves the value as it is.
- The whole file is one transaction: a wrong value, such as a price that is
  not a number, stops the import and nothing is changed.
- It writes the product and its attributes only, no stock, websites,
  categories or images. Run `bin/magento indexer:reindex` in Magento after it.

**Benchmark** (median of 3 runs, `/usr/bin/time -l`, same 1000-row/
13-attribute CSV gogento-rust's own Go-vs-Rust benchmark uses, same real
Magento database both this and the plain-PDO/Magento-bootstrap PHP scripts
in gogento-rust's `bench/` run against):

| | Import time | Max RSS |
|---|---|---|
| PHP, plain PDO + Magento bootstrap (no ORM) | 2.90s | 35.2 MB |
| **Laragento, `magmi:import`** | **4.44s** | **50.5 MB** |
| PHP, Magento's own `Model::save()` per row | 120.6s | 66.7 MB |

Eloquent's `upsert()` costs a real, measurable ~1.5x over hand-rolled PDO
on the identical batched-upsert shape against the identical database (the
query builder's grammar/binding layer isn't free) -- but it buys back
almost the entire 41x gap `Model::save()` pays for doing this one row at a
time, while staying fully within Eloquent idiom rather than dropping to
raw SQL. See the top-level `gogento-rust` repo's README for the full
Go/Rust/PHP comparison this benchmark is part of.

## Storefront

Three routes, backed by `app/Support/EavFlattener.php` (a small "flatten
this entity's EAV attributes into a plain array" helper, the same concept
GoGento's and gogento-rust's repository layers are built around):

| Route | Controller |
|---|---|
| `/` | `HomeController` -- catalog stats, a link into the most-populated category |
| `/category/{id}` | `CategoryController` -- paginated product grid |
| `/product/{id}` | `ProductController` -- detail page with category breadcrumbs |

The rules are Magento's (`app/Support/Catalog.php`): products and categories
that are switched off are not shown, the sizes and colors of a configurable
product have no page of their own, and prices come from Magento's price index,
so special prices and price rules are included.

```bash
php artisan serve
```

## Testing

```bash
php artisan test
```

The tests need a real Magento 2 database with products, on MySQL or
PostgreSQL. They work inside transactions, so nothing is left in it, but do
not use the database of a live shop. Without a database they are skipped.

They compare all 350 models with the database: every table, column, type and
primary key. All 798 relations run, and each must follow a foreign key of the
database (three have none in Magento), so it cannot lead to rows of something else. They also create, change and delete rows, import files
and open the pages of the storefront.
[GitHub](https://github.com/Genaker/laragento/actions) runs them on every
change with MySQL 8.4 and PostgreSQL 18.

# History 

After the releases of the VueStorefront and Hyva Theme (A brand-new frontend for Magento 2 without reusing Magento UI and using Laravel ecosystem as a base Alpine.JS / Tailwind CSS) everybody understands that the only way to build a good eCommerce Website is not to use M2 broken legacy frontend/backend functionality. I have been using this library for the last 3 years and see only benefits. Even if you need reimplement functionality from scratch it is much faster than reusing Adobe Commerce broken core framework bloatware.

**Why Laravel and Eloquent?**

Laravel is the most popular PHP framework. I have used different ORMs and Eloquent is the best.

# Magento ORM Concept

Data is the essence of any web application. Models are the essence of the ORM. A model is an abstraction that represents a magento table in the database. In Laragento, it is a class that extends base Eloquent/Model.

The model tells Eloquent several things about the entity it represents, such as the name of the table in the database and optionally which columns it has (and their data types).

A model has a name. This name does not have to be the same name of the Magento table it represents in the database. catalog_product_entity -> CatalogProductEntity. 

# Extend Base Magento Model

Customizations involve creating new Eloquent models that extend Magento base models. By extending a model, you inherit the full functionality of the parent model, while retaining the ability to add customization, scopes, event listeners, etc. Also, a Repository pattern can be used but it is another story. A base model represents a database table operation only.  

```
class ProductSimple extends CatalogProductEntity
{
   public static function boot()
    {
        parent::boot();

        static::addGlobalScope(function ($query) {
            $query->where('type_id', 'simple');
        });
    }
    
   public static function getBySku(string $sku) {
        return static::where('sku', $sku)->first();
   }
}
```

# Short names

The models are named after the tables of Magento, and some names are long. The most used ones have a short name too:

```
use Laragento\Product;
use Laragento\Order;

Product::whereAttribute('price', '>', 50)->get();      // the same class as Laragento\Models\CatalogProductEntity
Order::with('items', 'addresses')->latest()->first();   // Laragento\Models\SalesOrder
```

| | |
|---|---|
| Catalog | `Product` (CatalogProductEntity), `Category`, `CategoryProduct`, `ProductWebsite`, `ProductPrice`, `StockItem`, `Attribute`, `AttributeSet`, `AttributeOption`, `UrlRewrite`, `Review` |
| Customers | `Customer`, `CustomerAddress`, `CustomerGroup`, `Subscriber`, `Wishlist` |
| Orders | `Order`, `OrderItem`, `OrderAddress`, `OrderPayment`, `OrderStatusHistory`, `PaymentTransaction`, `Invoice`, `InvoiceItem`, `Shipment`, `ShipmentItem`, `ShipmentTrack`, `Creditmemo`, `CreditmemoItem` |
| Cart and prices | `Cart` (Quote), `CartItem`, `CartRule` (Salesrule), `PriceRule` (Catalogrule), `Coupon` |
| Shop | `Store`, `Website`, `Config` (CoreConfigDatum), `Page`, `Block` |

It is another name of the same class, so relations and `instanceof` work with both.

The relations are shorter too, `$order->items` is `$order->sales_order_items`:

| | |
|---|---|
| Product | `categories`, `websites`, `stock_items`, `options`, `tier_prices`, `gallery`, `variants`, `configurations`, `prices`, `stock`, `related`, `upsell`, `crosssell` |
| Category | `products`, `parents`, `children` |
| Customer | `website`, `addresses`, `orders` |
| CustomerAddress | `customer` |
| Cart | `items`, `addresses`, `payments` |
| Order | `customer`, `items`, `addresses`, `payments`, `invoices`, `shipments`, `creditmemos`, `history`, `transactions` |
| OrderItem | `order` |
| Invoice | `order`, `items`, `comments` |
| Shipment | `order`, `items`, `tracks`, `comments` |
| Creditmemo | `order`, `items`, `comments` |

```
Category::find(12)->products()->selectAttributes(['name', 'price'])->get();
Customer::with('orders.items')->firstWhere('email', 'anna@example.com');
```

# Attributes by their codes

The name and the price of a product are not in `catalog_product_entity`, Magento keeps them in other tables. You do not need
to know in which:

```
use Laragento\Models\CatalogProductEntity;

$products = CatalogProductEntity::forStore(1)
    ->selectAttributes(['name', 'price', 'color'])
    ->selectLabels(['color'])
    ->whereAttribute('status', 1)
    ->whereAttribute('price', '>', 50)
    ->orderByAttribute('price')
    ->get();

$products[0]->name;         // Joust Duffle Bag
$products[0]->price;        // 59.0
$products[0]->color;        // 49, the ID of the option
$products[0]->color_label;  // Black
```

| | |
|---|---|
| `forStore(1)`, `forStore('default')` | The store, by ID or code. Its value is used when there is one, otherwise the value for all stores, as in Magento. Write it first |
| `selectAttributes([...])` | Adds the values to the models |
| `selectLabels([...])` | Adds the text of the chosen option as `color_label`. For attributes with one option from a list |
| `whereAttribute()`, `orWhereAttribute()`, `whereAttributeIn()` | Conditions, as `where()` and `whereIn()` |
| `orderByAttribute()` | Order |

It works for products, categories, customers and their addresses, with the attributes that you or your modules added too. Orders,
invoices, shipments and credit memos have all their attributes in one table, and the same methods work there:

```
CustomerEntity::selectAttributes(['email', 'my_attribute'])->whereAttribute('my_attribute', 'VIP')->get();

SalesOrder::select('entity_id')->selectAttributes(['increment_id', 'grand_total'])->whereAttribute('status', 'pending')->get();
```

The values are for reading: `save()` writes only the columns of the table. The price is the attribute, without price rules; the
final prices are in `CatalogProductIndexPrice`.

For many products at once there is `Values::read()`. It reads any number of attributes with one query, whatever tables they are in,
and for hundreds of products it is several times faster than `selectAttributes()`:

```php
use Laragento\Eav\Values;

Values::read(new CatalogProductEntity(), [1, 2], ['sku', 'name', 'price', 'special_price'], store: 1);
// [1 => ['sku' => '24-MB01', 'name' => 'Joust Duffle Bag', 'price' => 34.0, 'special_price' => null], 2 => ...]
```

# Whole objects: a product, a category, a customer, an order

A product of Magento is in dozens of tables. You do not have to know them: ask for the parts by their names, as a model or as an array.
Both ways use the same rules of Magento and read every part for the whole list at once, so 100 products do not need more queries than 2.

```php
use Laragento\{Product, Category, Customer, Order};
use Laragento\Modules\{Products, Categories, Customers, Orders};

// models: Eloquent, for lists and your own conditions
$products = Product::with(['gallery', 'variants', 'prices', 'stock'])->limit(20)->get();
$products[0]->gallery->main()['image'];        // also ->photos() and ->videos()
$products[0]->prices['price'];                 // with special prices, price rules and tier prices
$products[0]->stock['in_stock'];
$products[0]->related;                         // without with() it is read now
Order::full()->find(1);                        // everything at once

// arrays: ready for JSON and for templates
Products::make()->get('MH01', with: ['gallery', 'configurations']);
Products::make()->full('MH01');
Orders::make()->full('000000001');
```

| | Model | Array |
|---|---|---|
| Product | `gallery`, `variants`, `configurations`, `prices`, `stock`, `related`, `upsell`, `crosssell` | `Products::get()` with `gallery`, `configurations`, `swatches`, `attributes`, `related`, `upsell`, `crosssell`, `grouped`; `Products::full()` |
| Category | `parents`, `children`, `products` | `Categories::get()` |
| Customer | `addresses`, `orders`, `wishlist` | `Customers::get()` with `addresses`, `orders`, `wishlist`, `is_subscribed`; `Customers::full()` |
| Order | `items`, `addresses`, `payments`, `invoices`, `shipments`, `creditmemos`, `history` | `Orders::make()->get('000000001')` with `items`, `addresses`, `payment`, `invoices`, `shipments`, `creditmemos`, `history`; `Orders::full()` |
| Invoice, Shipment, Creditmemo | `order`, `items`, `comments`, and `tracks` of a shipment | `Orders::invoice()`, `Orders::shipment()`, `Orders::creditmemo()` by the number |

`full()` works for all these models and for `Cart`. Another store view or group of customers:

```php
Product::with(['prices' => fn ($prices) => $prices->forStore(2)->forGroup(3)])->get();
```

- `Product::has('gallery')` and `has('variants')` work. Prices, stock and related products are counted in PHP, a query cannot look for them.
- These parts are for reading, changes of them are not saved.
- An order by its number, `Orders::invoice()` and `Customers::get()` can be of anybody: check first who asks. For the pages of a customer
  put the customer first, `Orders::make()->get($customer, '000000001')`: an order of somebody else is null then.

# Logic of Magento without Magento

Models read the tables. The modules in `Laragento\Modules` know the rules of Magento: which price is valid now, can this
quantity be bought, who may log in. They need only the database, so they work in Laravel, in any PHP script and inside Magento.

Modules are usual classes. `Prices::make()` gives the module anywhere, and Laravel puts it into a constructor:

```php
public function __construct(private Prices $prices) {}     // $this->prices->final('24-MB01')
```

Your version extends the module and is used everywhere after one line in a service provider:

```php
$this->app->singleton(Prices::class, MyPrices::class);     // class MyPrices extends Prices
```

For a shop on the Storefront see [Extending the store](storefront/docs/extending.md).

In 2.11 and before these functions were static: `Prices::final()` is `Prices::make()->final()` now.

```
use Laragento\Modules\{Addresses, Carts, Catalog, Categories, Checkout, Comparisons, Content, Currencies, Customers, Emails, Newsletter, Options, Orders, Prices,
    Products, Reports, Reviews, Search, Seo, Settings, Sitemap, Stock, Stores, Urls, Wishlists};

// Prices: special price, prices for quantities and groups, catalog price rules
Prices::make()->final('24-MB01');                          // 34.0
Prices::make()->final('24-MB01', group: 2, qty: 10);       // for wholesale, 10 pieces
Prices::make()->many([1, 2, 3], group: 0);                 // [1 => 34.0, ...], a page of a category with a few queries
Prices::make()->tiers('24-MB01');                          // ['5' => 30.0, '10' => 27.0]

// Stock
Stock::make()->check('24-MB01', 3);                        // null if it can be bought, otherwise 'out_stock', 'qty_available'...
Stock::make()->available('24-MB01');                       // 100.0
Stock::make()->available('24-MB01', store: 'de');          // of the stock of this website, with Multi-Source Inventory
Stock::make()->sources([$id], 'de');                       // [$id => [['code' => 'berlin', 'name' => 'Berlin', 'qty' => 7.0]]]

// Configurable products
Catalog::make()->options('MH01');                          // ['size' => ['XS', 'S', ...], 'color' => ['Black', ...]]
Catalog::make()->variant('MH01', ['size' => 'M', 'color' => 'Black']);   // ID of the simple product

// Everything for the page of a product, part by part
Products::make()->get('MH01');                             // name, texts, price, stock, rating
Products::make()->gallery('MH01');                         // pictures and videos
Products::make()->configurations('MH01');                  // attributes, and the price, stock and picture of every variant
Products::make()->swatches('MH01');                        // colors of the squares
Products::make()->related('MH01');                         // also upsell, crosssell, grouped, attributes
Products::make()->options('24-MB01');                      // customizable options: a text on the product, a date, a gift box with its price
Reviews::make()->list('MH01');
Reviews::make()->add('MH01', 'Great', 'Very warm', 'Anna', ['Rating' => 5]);   // waits for an approval, as always

// And of a category. The filters (layered navigation) with their numbers come from the tables, no search engine is needed
Categories::make()->tree();                                // the menu; also get, parent, parents, children
Categories::make()->products(14, ['color' => [49, 50], 'price' => [20, 50]], sort: '-price', page: 2);
Search::make()->products('black hoodie');                  // the same list with the same filters, see "Search"

// Addresses of pages, with redirects
Urls::make()->find('joust-duffle-bag.html');               // ['type' => 'product', 'id' => 1, 'redirect' => null, ...]
Urls::make()->product('24-MB01');                          // joust-duffle-bag.html

// Pages, blocks and widgets from the admin panel: HTML and lists of products
Content::make()->home();
Content::make()->page('about-us');
Content::make()->block('footer_links');
Content::make()->html('{{block id="footer_links"}}');     // as HTML, also {{widget}}, {{config}}, {{customVar}}, {{media}} and {{store}}
Content::make()->places(['default', 'cms_index_index']);   // what Content > Widgets puts on a page: ['content.top' => [...]]
Content::make()->notFound();                               // the page for wrong addresses

// Languages are store views, and every module takes one: Products::make()->get('MH01', store: 'de')
Stores::make()->views();                                   // for a switcher: ['de' => ['name' => 'Deutsch', 'locale' => 'de_DE', 'currency' => 'EUR', ...], ...]
Stores::make()->translate('joust-duffle-bag.html', 'default', 'de');   // the address of the same page in the other language
Currencies::make()->allowed();                             // ['USD' => 1.0, 'EUR' => 0.7067]
Currencies::make()->format(Currencies::make()->convert(52, 'EUR'), 'EUR', 'de_DE');   // 36,75 €

// Accounts: the same passwords and the same blocking after mistakes as in Magento
Customers::make()->register('anna@example.com', 'Strong-pass-1', 'Anna', 'Bond');
$customer = Customers::make()->login('anna@example.com', 'Strong-pass-1');   // null if it is wrong; checkPassword() is the same without the event
// With "Require Emails Confirmation" in Magento a new account cannot log in yet: send $customer->confirmation in your letter
Customers::make()->needsConfirmation($customer) && Customers::make()->confirm($customer->entity_id, $key);
Customers::make()->hasPassword($customer, 'Strong-pass-1');                  // before a change that needs the password again

// A cart and an order, which Magento sees as its own
$cart = Carts::make()->create($customer);                  // or Carts::make()->create() for a guest
Carts::make()->add($cart, '24-MB01', 2);
Carts::make()->add($cart, 'MH01', 1, ['size' => 'M', 'color' => 'Black']);
Carts::make()->add($cart, '24-MB01', 1, options: [7 => 'For Anna', 8 => 21]);   // customizable options: ID of the option => text or ID of the value
$cart->subtotal;
Carts::make()->maskedId($cart);                            // for a cookie, or to continue with the REST or GraphQL of Magento
Carts::make()->moveTo($cart, 'de', 'EUR');                 // the visitor has changed the language or the currency
Checkout::make()->coupon($cart, 'H20');
$address = ['firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'city' => 'Calder', 'region' => 'MI',
    'postcode' => '49628', 'country_id' => 'US', 'telephone' => '555-1234'];
Checkout::make()->totals($cart, $address);                 // discounts, delivery methods with prices, taxes, total; 'currency' has the same in EUR
Checkout::make()->place($cart, 'anna@example.com', $address, 'flatrate_flatrate', 'checkmo');   // 000000042
Emails::make()->sendOrder('000000042');                    // the e-mail about the order, once; Emails::make()->order() only returns it
Emails::make()->sendInvoice('000000007');                  // also sendShipment() with the tracking numbers, sendCreditmemo(), sendContact()
Orders::make()->hold('000000042', 'Call the customer');    // and release(), cancel(); comment() writes into the history
Orders::make()->ofGuest('000000042', 'Bond', '90001');     // an order without an account: the number, the last name, the e-mail or the postcode
Agreements::make()->list();                                // terms and conditions; check($ids) before the order
Alerts::make()->add($customer, 'MH01', 'stock');           // "tell me when it is in stock", or 'price'; Magento sends the e-mails
Orders::make()->ofCustomer($customer);
Addresses::make()->save($customer, $address);
Orders::make()->again($customer, '000000042', $cart);      // the same products once more
Wishlists::make()->add($customer, 'MH01');                 // also items, remove
$code = Wishlists::make()->share($customer);               // a list of presents: Wishlists::make()->shared($code) is for everybody, unshare() closes it
Comparisons::make()->add($customer, 'MH01');               // also ofCustomer, remove, clear; Comparisons::make()->of([$id, $other]) for a guest
Newsletter::make()->subscribe($customer);

// For search engines
Seo::make()->title('Chaz Kangeroo Hoodie');                // with the prefix and the suffix of the shop, or its default title
Seo::make()->product(Products::make()->get('MH01'), $url);         // structured data (JSON-LD); also breadcrumbs, shop
Seo::make()->robots();                                     // INDEX,FOLLOW
Sitemap::make()->parts();                                  // ['pages', 'categories', 'products-1']
Sitemap::make()->urls('products-1');                       // addresses, dates, priorities and pictures for sitemap.xml

// Settings: of the store, then of the website, then of the shop
Settings::make()->get('general/locale/timezone', store: 'default');

// Reports from the orders themselves, in the time zone of the shop
Reports::make()->sales('2026-12-01', '2026-12-31');        // by: 'month', 'year'
Reports::make()->bestsellers(limit: 20);
Reports::make()->customers();
Reports::make()->abandonedCarts(hours: 24);
Stock::make()->low(5);
```

When something is not possible, they throw `Laragento\Modules\ModuleException` and its message says why.

**They give the same as Magento.** On every change GitHub installs real shops and compares: the prices of all products for
three customer groups, 200 answers about the stock, addresses, passwords and tokens in both directions, and the totals of 60
random carts, half of them in a second currency, with eleven cart price rules, coupons, taxes and delivery. Then six carts are
ordered twice, here and in Magento: in USD and in EUR, with every type of customizable options, with virtual products. All values of both orders
must be the same. Magento makes an invoice for the order from here. The sitemap has the same addresses, dates and pictures.

**Search.** `Search::products()` is one door for all the search engines, and the answer has the same form with each of them. The first
engine that is ready answers:

| Engine | When | How |
|---|---|---|
| yours | after `Search::make()->using($engine)` | as you write it |
| `ElasticEngine` | after `Search::make()->using(new ElasticEngine)`, when Magento searches in Elasticsearch or OpenSearch | reads the index that Magento keeps there, without Magento; the address, the prefix and the login are the settings of Magento |
| `PostgresEngine` | the shop uses [Postgres Search](https://github.com/Genaker/postgento-search), as PostGento does | reads its index in the database, without Magento |
| `DatabaseEngine` | always, MySQL and Postgres | reads all the texts of the catalog, for shops with thousands of products |

GitHub checks that `PostgresEngine` finds the same products for one word as Magento. For several words you get the products with all of
them; Magento also adds the ones with any of them. Typos and search by meaning work only in Magento.

`ElasticEngine` asks the server with one HTTP request and needs no client library. When this application sees the server at another address
than Magento does, give it: `ElasticServer::make()->at('http://opensearch:9200')`. When the server does not answer in two seconds, the simple search
answers. It is the right one for MySQL with more than some thousands of products: there the simple search reads all the texts.

When Magento has not filled the index, or it is not there at all, `ElasticIndexer` does it without Magento:

```php
ElasticIndexer::make()->reindex('default');   // one store view, returns how many products are in the index
ElasticIndexer::make()->reindexAll();         // all store views
```

It is what `bin/magento indexer:reindex catalogsearch_fulltext` does: the same alias and name of the index (`magento2_product_1_v8` after
`_v7`), the same fields in a document — the attributes that Magento searches, filters and sorts by, the names of their options, the words of the
products inside a configurable, grouped or bundle one, categories with positions, prices of each customer group — so Magento and Luma read the result
too. The settings and the fields of the index are copied from the one that Magento has made; without it they are the ones Magento starts with. The new
index takes the place of the old one in one step when it is full, so the search always answers. Two things are not written: the titles of the options of a
bundle product (`options`) and the tax class of a product that has none.

An engine of your own needs two methods. Filters, prices and pages are ready; if your engine counts them itself, write `products()` too.

```php
class AlgoliaEngine extends Laragento\Search\Engine
{
    public function isReady(int $storeId): bool { /* is the index there? */ }

    public function ids(string $text, int $storeId): array { /* IDs of products, the best first */ }
}

Search::make()->using(new AlgoliaEngine);
```

**What the checkout knows:** cart price rules with all four actions and with conditions about the cart, the address and the
products; coupons and their limits; taxes, also when they are already inside of the prices; Flat Rate, Table Rates and Free Shipping; Check / Money
order and Bank Transfer. When a shop uses something else, there is an exception and no order.

**What can be bought:** simple, configurable and virtual products, and all of them with customizable options. A virtual product is a service or
a ticket: when there is nothing else in the cart, the checkout asks for no delivery (`Checkout::make()->place($cart, $email, $address, null, 'checkmo')`).

**One order for two clicks.** Give `Checkout::make()->place(..., key: $key)` any text that is made once for a checkout. When the same request comes again,
because of a second click or a lost connection, you get the number of the first order.

**The e-mail about an order** is the one of Magento: `Emails` reads Sales > Sales Emails (is it on, the sender, the copies) and the template chosen
there, if it was changed in the admin panel, otherwise it uses its own. `Checkout::place()` does not send it. It throws the event `Laragento\Events\OrderPlaced`,
and in its listener you call `Emails::make()->sendOrder($event->number)`. With "Asynchronous sending" Magento sends it with its cron, and `sendOrder()` does nothing.

**Cart price rules in Magento 2.4.6, 2.4.7 and 2.4.8 work in another way.** Magento changed the counting in 2.4.8 and again in 2.4.9, and
Laragento counts as 2.4.9 and Mage-OS do. For example, a rule "20% off from $200" now looks at the sum after the discounts of
the rules before it, and until 2.4.7 Table Rates counted products with free delivery twice. Carts without price rules are the same in all the
versions. In our test, where eleven rules meet in one shop, 11 of 60 carts are different in 2.4.8 and 47 of 60 in 2.4.6 and 2.4.7.
So if your shop has one of these versions and uses cart price rules, do not take orders with Laragento before you compare the totals.

**Multi-Source Inventory** works by itself when the shop has it. A website sells from its own stock: the quantities of its sources that are
enabled, together, without the orders that are not shipped yet. An order makes a reservation, as in Magento, and Magento takes the
products from a warehouse when it ships them. If the modules `Magento_Inventory*` are switched off, their tables are still there:
call `Inventory::make()->use(false)`.

**What stays in Magento:** other delivery services, refunds,
bundle, grouped and downloadable products in a cart, and customizable options with a file. Gift cards are a part of Adobe Commerce, and for it, where products have
`row_id`, the modules are not tested. Settings from `app/etc/env.php` and `config.php` are not seen. The catalog
shows prices as they were entered: with a tax inside or without it, there is no recounting for the visitor before the checkout.

## Events

In a Laravel application the modules send events of `Laragento\Events`, so your code can join in without changing them:

```php
use Laragento\Events\{OrderPlacing, PricesFound, ProductAdded};

Event::listen(fn (ProductAdded $event) => Log::info("{$event->qty} x {$event->product} in the cart {$event->cart->entity_id}"));
// a listener may change what was found: PricesFound, TiersFound, CatalogFound, TotalsCounted, AddressesFound, DeliveryFound, PaymentsFound
Event::listen(function (PricesFound $found) {
    $found->prices = array_map(fn ($price) => round($price * 0.9, 2), $found->prices);
});
// and refuse: OrderPlacing, ProductAdding, CustomerRegistering
Event::listen(fn (OrderPlacing $order) => $order->total > 5000 && throw new ModuleException('Call us to order for such a sum'));
```

`CatalogFound` hides products and categories, from everybody or from the one who is looking: `$found->hideProducts([$id])`, `$found->hideCategories([$id])`.
They are not in lists, search, the menu and the sitemap, and cannot be bought.

After something is done: `ProductAdded`, `CartUpdated`, `CouponChanged`, `OrderPlaced`, `OrderPaid`, `OrderCanceled`, `CustomerRegistered`,
`CustomerLoggedIn`, `CustomerChanged`, `WishlistAdded`, `NewsletterChanged`, `ReviewAdded`. Without Laravel's events nothing is sent.

## Payments

Stripe, PayPal, Square, Braintree, Authorize.Net, Flitt, WayForPay and payments from a bank account. The keys are in your project, and nothing is taken from the payment settings or modules of
Magento. Magento gets the result, the same as from its own modules: the order with its state, the invoice and the transaction.

```php
use Laragento\Modules\Payments;
use Laragento\Payments\{AuthorizeNet, BankAccount, Braintree, Flitt, PayPal, Square, Stripe, WayForPay};

// in a service provider; the talk with a provider is the work of its official SDK
Payments::make()->using(
    new Stripe(['secret' => env('STRIPE_SECRET'), 'webhook_secret' => env('STRIPE_WEBHOOK_SECRET')]),   // composer require stripe/stripe-php
    new PayPal(['client_id' => '...', 'secret' => '...', 'test' => true]),                              // composer require paypal/paypal-server-sdk
    new Square(['token' => '...', 'webhook_secret' => '...', 'test' => true]),                          // composer require square/square
    new AuthorizeNet(['login' => '...', 'key' => '...', 'test' => true]),                               // composer require authorizenet/authorizenet
    new Braintree(['merchant' => '...', 'public_key' => '...', 'private_key' => '...', 'test' => true]),   // composer require braintree/braintree_php
    new Flitt(['merchant' => '1549901', 'secret' => 'test']),                                           // composer require flittpayments/php-sdk
    new WayForPay(['merchant' => '...', 'secret' => '...']),                                            // composer require wayforpay/php-sdk
    new BankAccount(),
);

$number = Checkout::make()->place($cart, $email, $address, 'flatrate_flatrate', 'stripe');   // "Pending Payment", the products are reserved
$url = Payments::make()->start($number, $back, $cancel, $notify);                            // send the customer to this page
Payments::make()->sync($number);                      // when the customer is back: paid, processing, open or canceled
Payments::make()->notice('stripe', $request);         // a message of the provider (webhook)
Payments::make()->cancel($number);                    // the customer does not want to pay
Payments::make()->expire(60);                         // from the scheduler: nobody has paid for an hour
```

- The customer types the card on the page of the provider, so its number never comes to your server. For Braintree and Authorize.Net the page
  is one of `Laragento\Api::routes()`, and the fields for the card in it are frames of the provider, so the number does not come to you either.
- An account of Square, Braintree and Authorize.Net has one currency, USD if you say nothing: `'currencies' => ['EUR']`. Braintree can have more:
  `'accounts' => ['USD' => '...', 'EUR' => '...']`. 3-D Secure, which banks in Europe want, is not there yet for Braintree and Authorize.Net. After 5 declined cards the order is canceled.
- Authorize.Net gets the address (IP) of the customer for its fraud filters. Behind a proxy or a CDN tell Laravel about it with `trustProxies`, or all
  customers have one address there and good payments are held. A held payment waits until you approve or decline it in the panel of Authorize.Net.
- The truth is always the answer of the provider to our question. A message only says which payment to ask about.
- Paid: the invoice, the transaction, the state "Processing" and the event `OrderPaid`. Not paid: the order is canceled, the products and the
  coupon are free again, the cart is open again, and there is the event `OrderCanceled`.
- Another sum or currency than in the order: "Suspected Fraud", without an invoice. Money for an order that is canceled already goes back.
- Flitt has a public shop for tests, the keys above: the card 4444 5555 1111 6666 is paid, 4444 1111 5555 6666 is declined.
- WayForPay has a public account for tests, `test_merch_n1` with the key `flk3409refn54t54t*FNJRET`. It shows the real page and declines every card, so
  a payment that succeeds needs your own account.

**From a bank account** (USA, dollars). The customer gives the routing number and the account number, the order is "Pending", and your own
process takes the money, in the way your bank wants it:

```php
$number = Checkout::make()->place($cart, $email, $address, 'flatrate_flatrate', 'bankaccount',
    details: ['holder' => 'Anna Bond', 'type' => 'checking', 'routing' => '021000021', 'account' => '000123456789']);

foreach (Payments::make()->waiting('bankaccount') as $number) {
    $account = Payments::make()->account($number);          // holder, type, routing, account: for the bank, never for a log
    Payments::make()->confirm($number, 'ACH-1');            // the money is there: the invoice and "Processing"
    Payments::make()->decline($number, 'No such account');  // or not: the order is canceled, and the account number is erased
}
```

The routing number is checked with its control digit. The account number is encrypted with the key of the shop, as Magento encrypts, and
everybody else sees only its last 4 digits. After a paid order it stays encrypted, for a refund.

**Your own way to pay** is a class: extend `Laragento\Payments\Gateway` (`code`, `start`, `check`, `notice`, `refund`) for a provider with a page,
`Laragento\Payments\FormGateway` (`code`, `form`, `pay`, `check`, `refund`) for one that gives only fields for the card,
or `Laragento\Payments\Manual` (`code`, `fields`, `read`) for one that is paid later. The orders, invoices and the stock are done already.
There is a skill for AI assistants, [laragento-payment](.claude/skills/laragento-payment/SKILL.md), with a whole example and a list of checks; it is a
guide for people too. For Claude Code, copy it to your project and ask, for example, "add Mollie as a payment method":

```
mkdir -p .claude/skills && cp -R vendor/genaker/laragento/.claude/skills/laragento-payment .claude/skills/
```

In the API, `POST carts/{cart}/order` with `return_url` and `cancel_url` answers with `payment_url`, `GET carts/{cart}/payment` says what is with the
payment, and the messages of providers come to `POST payments/{code}/webhook`. Refunds and credit memos are made in the panel of the provider and in
the admin panel of Magento.

## Cache

The settings, store views, currencies and the menu are asked many times for one page. Give the modules a cache, and a product page
of the demo store makes about 100 queries instead of 490:

```php
use Laragento\Modules\Cache;

Cache::make()->using(cache()->store('file'));                               // any PSR-16 cache; without this line nothing is kept
Cache::make()->using(cache()->store('redis'), 3600, ['config', 'data']);    // only some types, for one hour

Cache::make()->clearTags(['cat_p_12', 'cat_c_4']);    // the tags of Magento: a product and a category
Cache::make()->clearTags(['review_block', 'store_group']);   // a changed rating; a changed store, also 'website' and 'store'
Cache::make()->clearType('FPC');                      // all pages; the types are config, data and FPC
Documents::make()->using(true);                       // attributes from the JSON index of PostgreSQL, when the shop has it (Genaker_PgFlatIndex)
Documents::make()->using(false, forFilters: true);      // only the options that the filters of a category count come from there
Categories::make()->using(new ElasticListing);          // lists and filter counts from the search index of Magento, else from the tables
Products::make()->keep(fn () => true);                // a product and the cards of lists are kept without prices and stock, one entry for a product,
                                                      // while one short query says that it was not saved; prices and stock are read each time
Cache::make()->live();                                // an admin panel: only the type config is used in this request, clearing works
Cache::make()->clearType('FPC', ['cat_p_12']);        // only the pages with this product
Cache::make()->clear();                               // everything
```

`FPC` is for ready pages, which your application makes: `Cache::make()->get('FPC', $key)`, `Cache::make()->put('FPC', $key, $html, Cache::make()->tags(), $started)`,
where `Cache::make()->tags()` are the products, categories and texts that were shown. The [Laravel Storefront](storefront/README.md#cache) does this, and
Magento clears its pages as it does with Varnish. In Octane or a queue worker call `Cache::make()->newRequest()` before each request or job.

### Loading together

A list needs the same number of queries for 2 products and for 200: names, prices, stock, pictures and addresses are loaded for all of them at once. If you call several methods for one page, put them in a batch, and what they have in common is loaded once. It works without a cache too. `Products::make()->prepare('MH01')` at the beginning of a batch reads the product and all its related products together.

```php
$page = Cache::make()->batch(fn () => [
    'product' => Products::make()->get('MH01'),
    'choices' => Products::make()->configurations('MH01'),
    'related' => Products::make()->related('MH01'),
]);
```

Galleries, variants, swatches and the other parts are not in a list by default. `load()` adds them to all of its products at once:

```php
$items = Categories::make()->products(12)['items'];
$items = Products::make()->load($items, ['gallery', 'configurations', 'swatches']);
```

Everything is forgotten at the end of the batch, so prices and stock are never old. Use it only for reading: a change made inside is not seen until the end.

## JSON API

One line in `routes/api.php` of a Laravel project gives all of this to a browser or a mobile application:

```
Laragento\Api::routes();
Laragento\Api::docs();     // if you want it: Swagger UI at /api/docs and OpenAPI at /api/openapi.json
```

Laravel puts everything from this file under `/api`: the first address below is `https://shop.example.com/api/page/...`.

| Address | What it does |
| --- | --- |
| `GET page/{path}` | what is at this address: a product or a category with its content, or a redirect. With `?include=all` it is the whole page with one request |
| `GET stores`, `GET currencies` | languages and currencies |
| `GET categories`, `categories/{id}`, `categories/{id}/products?filter[color]=49,50&filter[price]=20-50&sort=-price&page=2` | the menu, a category, its products with filters. `categories/{id}?include=products` is both together |
| `GET categories/{id}/filters?filter[color]=49` | only the filters, with the number of products for each option |
| `GET search?q=black hoodie` | the same for a search |
| `GET products/{id}` or `products/sku/{sku}`, `?include=gallery,related` or `?include=all` adds parts to it, and after it `/options`, `/configurations`, `/swatches`, `/gallery`, `/attributes`, `/related`, `/upsell`, `/crosssell`, `/grouped`, `/reviews` | a product, part by part |
| `POST products/{id}/reviews` | a new review |
| `POST carts`, `GET carts/{cart}`, `POST carts/{cart}/items`, `PUT` and `DELETE carts/{cart}/items/{sku}` or `carts/{cart}/lines/{line}` | a cart. `custom[7]=For Anna` are customizable options; one product with different options is several lines |
| `PUT carts/{cart}/store` with `store` and `currency` | the cart in another language or currency |
| `PUT carts/{cart}/coupon`, `GET carts/{cart}/totals`, `GET payments`, `GET countries`, `POST carts/{cart}/order`, `GET` and `DELETE carts/{cart}/payment` | the checkout |
| `POST customer/token`, `DELETE customer/token`, `POST customer`, `GET customer` | login, logout, registration |
| `PUT customer`, `customer/addresses`, `customer/orders`, `customer/orders/{number}`, `POST customer/orders/{number}/reorder` | the account |
| `agreements`, `contact` | terms and conditions, whose IDs go to `agreements` of the order; a message to the shop |
| `POST orders/find` | an order without an account |
| `customer/alerts` | "tell me when": in stock, or a lower price |
| `customer/wishlist`, `newsletter` | the wish list and the newsletter |
| `customer/wishlist/share`, `wishlists/{code}` | opens the wish list for everybody who has the code, and shows it |
| `compare?skus=24-MB01,24-MB04`, `customer/compare` | products side by side with the attributes that are "Comparable on Storefront"; the list of a customer is the one of Magento |

A customer is the header `Authorization: Bearer <token>`. The tokens are the ones of Magento: a token from its REST is good here
and one from here is good there. For that give the key of `app/etc/env.php` to `Laragento\Modules\Tokens::useKey()`. With a token
`carts/mine` is the cart of the customer.

Send the header `Idempotency-Key` with `POST carts/{cart}/order`, a new random text for each checkout. A repeated request then returns the same
order with the code 200 and the header `Idempotency-Replayed: true`, and does not make a second one.

The header `Store: de` chooses the store view, as in the API of Magento.

### Only the fields you need

`fields` leaves only these fields in an answer, also inside of others, and in a list in every element of it:

```
GET /api/products/sku/MH01?fields=price                              {"price": 52}
GET /api/products/sku/MH01?fields=name,price,gallery.image
GET /api/categories/14/products?fields=total,items.name,items.price
```

What a product or a list does not need is not read from the database. The same in PHP:

```php
Products::make()->get('MH01', fields: ['name', 'price', 'gallery.image']);
Categories::make()->products(14, fields: ['items.name', 'items.price']);
```

With `include` and `fields` together there are both the fields and the parts. The older names `with=gallery` and `color=49` work too.

### JSON:API

With the header `Accept: application/vnd.api+json` the same addresses answer in the standard [JSON:API](https://jsonapi.org), so a frontend can use
any ready client for it. It is made with the JSON:API resources of Laravel itself: Laravel 13 has them, and 12 since December 2025. With an older one the answer is 406.

```
GET /api/categories/14/products?filter[color]=49&sort=-price&page[number]=2&page[size]=24&fields[products]=name,price

{"data": [{"type": "products", "id": "388", "attributes": {"name": "...", "price": 52}}],
 "meta": {"total": 6, "filters": [...]}, "links": {"self": "...", "first": "...", "prev": "...", "next": null, "last": "..."}, "jsonapi": {"version": "1.1"}}
```

Related products and the categories around are `relationships`, with their data in `included`. Mistakes are `errors`. The type of a product
(simple, configurable) is `product_type`, because `type` is a word of the standard. A body can be `{"data": {"type": "...", "attributes": {...}}}`.

# Laravel Storefront: a whole store

The folder [storefront](storefront) has an online store on Laravel with all of this: categories, filters, swatches, cart, checkout on one page,
accounts, languages and currencies. It runs by itself, only the database of Magento is needed:

<p>
  <img src="storefront/docs/screenshots/home.jpg" width="49%" alt="Storefront: home page">
  <img src="storefront/docs/screenshots/category.jpg" width="49%" alt="Storefront: category with filters">
  <img src="storefront/docs/screenshots/product.jpg" width="49%" alt="Storefront: product page">
  <img src="storefront/docs/screenshots/search.jpg" width="49%" alt="Storefront: search">
  <img src="storefront/docs/screenshots/cart.jpg" width="49%" alt="Storefront: cart">
  <img src="storefront/docs/screenshots/checkout.jpg" width="49%" alt="Storefront: checkout on one page">
  <img src="storefront/docs/screenshots/compare.jpg" width="49%" alt="Storefront: comparison of products">
</p>
<p>
  <img src="storefront/docs/screenshots/mobile-category.jpg" width="24%" alt="Storefront on a phone: category">
  <img src="storefront/docs/screenshots/mobile-product.jpg" width="24%" alt="Storefront on a phone: product page">
</p>

```
composer create-project genaker/laragento-storefront my-shop
```

## Speed of the Storefront

Measured against the Luma theme of Magento on the same computer and the same catalog, with the full page cache off on both sides:
the pages that have to be built.

<p>
  <img src="storefront/docs/performance/server-time.png" width="100%" alt="Server response time: Laragento Storefront and Magento Luma on MySQL and PostgreSQL">
</p>

| | Magento Luma | Laragento Storefront |
|---|---|---|
| Category page, server time (MySQL / PostgreSQL) | 239 ms / 234 ms | 60 ms / 53 ms |
| Product page, server time (MySQL / PostgreSQL) | 129 ms / 130 ms | 36 ms / 37 ms |
| Database queries for a category page | 158 | 18 |
| Category pages per second, 8 PHP workers (MySQL / PostgreSQL) | 18.0 / 15.5 | 51.9 / 59.5 |
| Requests and weight of a category page in the browser, with gzip | 239 requests, 921 KB | 19 requests, 145 KB |

Lighthouse, the test behind Google PageSpeed (performance / accessibility / best practices / SEO), with gzip in all three:

| Page | Luma, phone | Hyvä, phone | Storefront, phone | Luma, desktop | Hyvä, desktop | Storefront, desktop |
|---|---|---|---|---|---|---|
| Home | 76 / 97 / 93 / 91 | 99 / 100 / 96 / 91 | **100 / 100 / 100 / 100** | 96 / 97 / 96 / 91 | 100 / 100 / 96 / 91 | **100 / 100 / 100 / 100** |
| Category | 77 / 97 / 96 / 91 | 99 / 100 / 96 / 91 | **100 / 100 / 100 / 100** | 89 / 97 / 96 / 91 | 100 / 100 / 96 / 91 | **100 / 100 / 100 / 100** |
| Product | 77 / 89 / 96 / 91 | 99 / 96 / 96 / 91 | **100 / 100 / 100 / 100** | 97 / 90 / 96 / 91 | 100 / 96 / 96 / 91 | **100 / 100 / 100 / 100** |

On a phone, Luma → Hyvä → Storefront (medians of three Lighthouse runs):

| Page | FCP | LCP | Whole page | JavaScript |
|---|---|---|---|---|
| Home | 1.7 → 1.4 → 0.8 s | 7.0 → 1.6 → 1.6 s | 1.06 MB → 205 KB → 176 KB | 625 KB → 16 KB → 25 KB |
| Category | 1.7 → 1.6 → 1.2 s | 6.3 → 1.9 → 1.7 s | 921 KB → 178 KB → 145 KB | 634 KB → 16 KB → 25 KB |
| Product | 1.7 → 1.6 → 0.8 s | 5.9 → 2.1 → 1.5 s | 1.04 MB → 292 KB → 234 KB | 714 KB → 16 KB → 25 KB |

The server needs 205 ms with Hyvä and 56 ms here for a category, 164 ms with Hyvä and 36 ms here for a product (MySQL).

<p>
  <img src="storefront/docs/performance/pages-per-second.png" width="100%" alt="Pages per second: Laragento Storefront and Magento Luma">
</p>

It is one laptop, Apache with PHP-FPM, lists from OpenSearch, and a catalog of 2,000 products; Luma and Hyvä 1.5.7 were measured as installed. All numbers, the features and how it was measured are in the report:
[Laragento Storefront: performance and features (PDF)](storefront/docs/performance/laragento-storefront-vs-luma-performance.pdf).

# A model for another table

For a table of Adobe Commerce (Enterprise), of another module or of your own, write a model in your project. There is a
skill for AI assistants, [laragento-model](.claude/skills/laragento-model/SKILL.md): it reads the table, writes the class with
its relations and checks it. For Claude Code, copy it to your project and ask, for example, "make a model for magento_giftcardaccount":

```
mkdir -p .claude/skills && cp -R vendor/genaker/laragento/.claude/skills/laragento-model .claude/skills/
```

It is also a short guide for people.

# Documentation 
This solution doesn't require documentation because it reuses a widely used software development tool vs Magento 2 in-house built framework. 

**Official Eloquent Documentation:** https://laravel.com/docs/eloquent 

If you have any issues and Enterprise (Adobe Commerce) Version support create a ticket or drop me an email at: yegorshytikov@gmail.com

# Install Laragento 

In a Magento shop, a Laravel project or any other PHP project:

```
composer require genaker/laragento
```

Only the models and Laravel's database library are installed. The application of this repository (the import and the
storefront) stays out of your project. The storefront is a package of its own, `composer create-project genaker/laragento-storefront my-shop`;
for the import clone the repository and run `composer install`.

# Versions and conflicts in Composer

Magento and Laravel use some of the same packages, such as `brick/math`, `psr/container` and `psr/clock`, and one shop can
have only one version of each. So Laragento asks for one package of Laravel, `illuminate/database`, in any version from 10
to 13, and Composer takes the newest one that fits your shop:

| Magento | PHP | Laravel's database library that Composer takes | Packages of Magento that change |
|---|---|---|---|
| 2.4.4, 2.4.5, 2.4.6 | 8.1 | 10 | none |
| 2.4.7 | 8.2 | 12 | none |
| 2.4.8, 2.4.9 | 8.3 | 12 | none |

Magento itself does not use Laravel or Carbon. There can be a conflict only when another module of your shop needs an old
version of them, for example Laravel 9 or older. Then:

1. `composer why-not illuminate/database 12` names the package that is in the way.
2. Update the module that asks for the old version. Usually this is enough.
3. `composer require genaker/laragento -W --dry-run` shows what would change if Composer may also update installed packages.
   If you agree with the list, run it without `--dry-run`.
4. If your shop needs a version that is not in our range, open an issue.

Do not use `--ignore-platform-reqs`, an alias such as `"3.0 as 2.0"`, or a second `vendor` folder inside a module. PHP
loads a class only once, so both sides get the version that was loaded first: Composer is quiet, and the shop breaks later.

# Other PHP Framework (not Laravel and Magento) Setup

Here you have to configure the database to work with Magento. First, you should include the Composer autoload file if not already loaded:
```
require __DIR__ . '/vendor/autoload.php';
```
Now you must set your Magento2 database params:
```
$params = array(
    'database'  => 'database_name',
    'username'  => 'username',
    'password'  => 'pa$$word',
    'prefix'    => '' 
);
Laragento\DB::connect($params);
```
You can specify all Eloquent params, but some are default (but you can override them).
```
'driver'    => 'mysql',
'host'      => 'localhost',
'charset'   => 'utf8mb4',
'collation' => 'utf8mb4_unicode_ci',
'prefix'    => '', 
```
With the settings of a Magento shop from its `app/etc/env.php`, the table
prefix and PostgreSQL included:
```
Laragento\DB::connectMagento('/var/www/magento');

echo Laragento\Models\CatalogProductEntity::count();
```

It is better to use it as a separate entry point in its own directory, together with Laravel.

# Laravel Magento with Tinker (REPL)

Laravel Tinker is a powerful REPL for the Laravel framework, powered by the PsySH package.

# Tables with a primary key of several columns

`save()` and `delete()` work for them too, but `find()` does not, because it takes one value. Use `where()`:
```
$link = Laragento\Models\CatalogProductWebsite::where('product_id', 1)->where('website_id', 1)->first();
$link->delete();
```

# Tinker Installation

All Laravel applications include Tinker by default. However, you may install Tinker using Composer if you have previously removed it from your application:

```
composer create-project laravel/laravel laragento 
cd laragento
composer require laravel/tinker
composer require genaker/laragento
```

Set proper DB to connect in the **.env**  file:

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=root
DB_PASSWORD=
```

# Tinker Usage

Tinker allows you to interact with your entire Laravel application on the command line, including your Eloquent models (Laragento), jobs, events, and more. To enter the Tinker environment, run the tinker Artisan command:
```
php artisan tinker

$product = Laragento\Models\CatalogProductEntity::first();

$products = Laragento\Models\CatalogProductEntity::where('sku', '21157')->first();

$products = Laragento\Models\CatalogProductEntity::where('sku', '21157')->with('catalog_product_entity_varchars')->get();

$orders = Laragento\Models\SalesOrder::limit(10)->with('sales_order_items', 'sales_invoices', 'sales_order_payments', 'sales_creditmemos', 'sales_order_addresses', 'sales_shipments', 'customer_entity')->get(); 
$orders->toJson();

$creditMemo = Laragento\Models\SalesCreditmemo::limit(1)->with('sales_order','sales_creditmemo_items','sales_creditmemo_comments', 'sales_creditmemo_items')->get(); $creditMemo->toArray()

$invoices = Laragento\Models\SalesInvoice::limit(1)->with('sales_order','sales_invoice_items','sales_invoice_comments')->get(); $invoices->toJson();

```
# Example of the Magento Order to ERM implementation 

```
require __DIR__ . '/vendor/autoload.php';

$orders = Laragento\Models\SalesOrder::whereNull('sync_status')->with('sales_order_items', 'sales_invoices', 'sales_order_payments', 'sales_creditmemos', 'sales_order_addresses', 'sales_shipments', 'customer_entity', 'sales_payment_transactions')->get();
 
foreach ($orders as $order) {
    $response = $erp->orderAPI($order->toJson());
    if ($response->responseCode === 200) {
        $order->sync_status = 'sent_to_erp';
        $order->save();
    } else {
        echo "Error";
    }
}

```
No ObjectManager, DI, and other stuff is required. 

# Laravel/Eloquent and static::methods

Some Magento 2 bloatware lovers hate static methods. For those guys Laravel has a solution...

Static Example: 
```
$user = User::find(1);
var_dump($user->name);
```

Laravel isn't using a static method, you are. Another way to do this which you are probably looking for is to use dependency injection, which Laravel makes very easy because it can be done automatically. So in whatever class you are using your User model in, you should be setting up something like this in the constructor...

```
public function __construct(User $user)
{
    $this->user = $user;
}
```

And then you can modify your code to not use the static bindings.

```
$user = $this->user->find(1);
var_dump($user->name);
```

More about Eloquent you can watch here:

https://www.youtube.com/watch?v=uyQH90okBNQ&list=PL8nVHL94VZ18EGJX9iSR01Xx7vgzX6Uar

# Integration with Magento 2 Framework

```
composer require genaker/laragento
```

It installs next to Magento 2.4.7, 2.4.8, 2.4.9 and PostGento, and no package of Magento is changed;
[GitHub](https://github.com/Genaker/laragento/actions) checks it on every change, also in a compiled shop. Connect once,
in your module or script, after Magento has started:

```
Laragento\DB::connectMagento(BP); // the open connection of Magento, not a second one

$orders = Laragento\Models\SalesOrder::with('sales_order_items')->latest('entity_id')->limit(10)->get();
```

- Both work on one connection. A model sees what Magento has not committed yet, `DB::transaction()` inside a
  transaction of Magento is a part of it, and a rollback in Magento takes back the changes of the models too.
- For a connection of its own use `Laragento\DB::connect(Laragento\DB::paramsOfMagento(BP))`.
- Models write to the tables only. Magento's events, indexers and cache know nothing about it.

Overhead of loading Laravel with 100 product in magento is : 0.0051751136779785 seconds 
10 products: 0.0026481151580811 seconds.
Just autoload:  0.00015616416931152 seconds.
So, there is no overhead of adding this life hack to Magento. Magento 2 framework is an instinct dinosaur. 

# Magento GraphQL for Laravel/Eloquent

Lighthouse is a GraphQL framework that integrates with MAgento Eloquent Laravel application. It takes the best ideas of both and combines them to solve common tasks with ease and offer flexibility when you need it.

More information:

https://lighthouse-php.com/

It is really Cool Magento developers can enjoy building modern software and not just debug and troubleshoot broken MAgento 2 

# Debug Queries using the Laravel Query Log
Laravel query log that collects all queries within a request. You can enable this log, run your query and dump the output.

```
DB::enableQueryLog();

App\User::query()
    ->where('created_at', '<', now()->subYear())
    ->with('assignedApps', 'courses')
    ->orderBy('email', 'asc')
    ->limit(5)
    ->get();

dump(DB::getQueryLog());
```

# Listening For Query Events

If you would like to receive each SQL query executed by your application, you may use the listen method. This method is useful for logging queries or debugging. You may register your query listener in a service provider:

app/Providers/AppServiceProvider.php

```
<?php

namespace App\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        DB::listen(function ($query) {
           var_dump(
                $query->sql,
                $query->bindings,
                $query->time
            );
        });
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        //
    }
}
```

## Seed Magento table data

Using Laragento together with https://github.com/orangehill/iseed we can generate a new seed file based on data from the existing Magento database table.
