# Laravel Storefront

A small online store that sells the products of your Magento 2 shop. It is a separate Laravel application: Magento does not have to
run, only its database is used. The products, prices, customers, carts and orders are the ones of Magento, and an order from here is
in its admin panel at once.

It has ready pages and a JSON API for a frontend of your own. It is built on [Laragento](../README.md): take it as a start for your shop.

<p>
  <img src="docs/screenshots/home.jpg" width="49%" alt="Storefront: home page">
  <img src="docs/screenshots/category.jpg" width="49%" alt="Storefront: category with filters">
  <img src="docs/screenshots/product.jpg" width="49%" alt="Storefront: product page">
  <img src="docs/screenshots/search.jpg" width="49%" alt="Storefront: search">
  <img src="docs/screenshots/cart.jpg" width="49%" alt="Storefront: cart">
  <img src="docs/screenshots/checkout.jpg" width="49%" alt="Storefront: checkout on one page">
  <img src="docs/screenshots/compare.jpg" width="49%" alt="Storefront: comparison of products">
</p>
<p>
  <img src="docs/screenshots/mobile-category.jpg" width="24%" alt="Storefront on a phone: category">
  <img src="docs/screenshots/mobile-product.jpg" width="24%" alt="Storefront on a phone: product page">
</p>

## Speed

Measured against the Luma theme of Magento on the same computer and the same catalog, with the full page cache off on both sides:
the pages that have to be built.

<p>
  <img src="docs/performance/server-time.png" width="100%" alt="Server response time: Laragento Storefront and Magento Luma on MySQL and PostgreSQL">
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
  <img src="docs/performance/pages-per-second.png" width="100%" alt="Pages per second: Laragento Storefront and Magento Luma">
</p>

It is one laptop, Apache with PHP-FPM, lists from OpenSearch, and a catalog of 2,000 products; Luma and Hyvä 1.5.7 were measured as installed. All numbers, the features and how it was measured are in the report:
[Laragento Storefront: performance and features (PDF)](docs/performance/laragento-storefront-vs-luma-performance.pdf).

### A working store

Three things make PHP itself fast, and all of them belong to the deployment:

```
composer install --no-dev --classmap-authoritative   # every class from one list, no looking for files
php artisan optimize                                 # the config, the routes, the events and the templates are made once
```

- OPcache is on, with `opcache.validate_timestamps=0`, `opcache.memory_consumption=256` or more and `opcache.max_accelerated_files=20000`.
  Then PHP does not look whether a file has changed, so restart PHP-FPM after every deployment.
- After a change of `.env` or of a file in `config/` run `php artisan optimize` again; `php artisan optimize:clear` goes back to reading the files.
- A module adds its settings to the config in `register()`. With a cached config that runs again on every request, so it adds a value only once
  (`array_unique`), as the modules of the store do.

Where the time of a page goes, in PHP and in SQL, is shown by Telescope (see "Pulse and Telescope").

## Start

PHP 8.3 or newer with `intl`, and a Magento 2.4 with the database on MySQL, MariaDB or PostgreSQL ([PostGento](https://github.com/Genaker/postgento)).

```
composer create-project genaker/laragento-storefront my-shop
cd my-shop
# write the folder of your Magento to MAGENTO_ROOT in .env
php artisan serve
```

Open http://localhost:8000. When Magento is on another computer, `.env` has settings for the database, the key and the pictures.

**It writes to the database of the shop**: carts, customers, addresses, reviews and orders are real. Try it on a copy first.

## What is there

- Home page, text pages, blocks and product widgets from the admin panel
- Menu, categories with filters, sorting and pages; search with suggestions
- Products with a gallery, color and size swatches, related products and reviews
- Customizable options: texts, lists, checkboxes and dates, each with its price
- Cart in a side panel and on a page, coupons and cart price rules
- Checkout on one page: contact, address, delivery and payment, with the taxes and the total counted at once.
  For virtual products (services, tickets) there is no delivery. Two clicks on the button make one order
- The e-mails about an order and, after a payment online, about its invoice, with the templates and the settings of Magento. For an
  invoice, a shipment or a refund that is made in the admin panel Magento sends the e-mail itself
- An order shows its shipments with links to UPS, USPS, FedEx and DHL, its invoices and refunds. Without an account it opens at
  `/sales/guest/form` with the number, the last name, and the e-mail or the postcode
- "Contact Us" at `/contact`, to the address in Stores > Configuration > General > Contacts
- Terms and conditions before "Place Order", from Stores > Terms and Conditions, when they are on in Magento
- "Notify me when this product is in stock" and "when the price drops", when Product Alerts are on in Magento. Its cron sends the e-mails
- "I am not a robot" of Google or Cloudflare, off without keys, see [below](#captcha)
- Stripe, PayPal, Square, Braintree, Authorize.Net, Flitt, WayForPay and a bank account, see [Payments](#payments); Check / Money order and Bank transfer. While no payment online is on,
  "Credit card" is a demonstration: it is always declined, and the number never leaves the browser
- Wish list and comparison: a heart and a scale on every product, with counters at the top of the page, without a reload. Guests compare
  too, and their list goes to the account when they log in. The rows are the attributes with "Comparable on Storefront", at most
  10 products, and "Only differences" hides the rows that are the same. Both lists are the ones of Magento
- Multi-Source Inventory: the website sells from its own stock, all warehouses together, without the orders that are not shipped yet.
  The page of a product shows how many are left, `STORE_QUANTITY=total`; `warehouses` also lists every warehouse, `no` hides the numbers
- A wish list can be a list of presents: "Share the list" gives a link for family and friends, without an account. They see the first name
  and the products, and can buy them. "Stop sharing" closes the link for ever. The address and the code are the ones of Magento
- Registration, login with the passwords of Magento, orders that can be repeated, address book, newsletter, a link for a
  forgotten password
- Languages are the store views of Magento, as always: the switcher shows the views of the website, and a product opens at its address
  in the other language. The words of the pages are in `lang/`, as in Laravel; there is English and Ukrainian. For German add `lang/de.json`, or take
  what the shop on Magento has already: `php artisan laragento:translations:import de_DE /var/www/magento` reads the language packs, the
  `i18n/de_DE.csv` of modules and themes and the inline translations of the admin panel, and writes the texts of the store to `lang/de.json`
  (`%1` of Magento becomes `:name`). About a third of the texts are texts of Magento too; `--missing` lists the rest, and the skill
  `laragento-translation` in `.claude/skills` tells Claude how to translate them
- Currencies from Stores > Currency, with their rates. The order is in the currency of the customer
- Pictures in the size of their place, as AVIF and WebP in `<picture>`: `<x-picture :url="$item['image']" :widths="[240, 480]" />` or
  `Pictures::url($url, width: 480, format: 'avif')`. A picture is made at its first request and kept in `public/img`; delete the folder to
  make them again. Pages are sent compressed. `STORE_PICTURES=false` and `STORE_GZIP=false` switch these off
- Pulse and Telescope to see slow pages, queries and errors, see [below](#pulse-and-telescope)
- For search engines: titles and descriptions of Magento, canonical addresses, links between languages, structured data, `robots.txt` and `sitemap.xml`
- The same as JSON at `/api`, with the tokens of Magento, see [JSON API](../README.md#json-api)

Simple, configurable and virtual products can be bought. The other types and other delivery services stay in Magento.

## Themes

The look is a folder in `themes/`, and `STORE_THEME` in `.env` is its name. The default one is `themes/laragento`. Your own theme has only
what is different, everything else is taken from the default one, so an update of the store does not touch your files.

| In `themes/my-shop` | |
|---|---|
| `theme.css` | Colors and small changes: `:root { --ink: 23 53 42; --accent: 176 74 16; }`. Node.js is not needed |
| `views` | Templates that you change, with the same names: copy `themes/laragento/views/components/logo.blade.php` to `themes/my-shop/views/components/logo.blade.php` |
| `lang` | Your words, `en.json`: `{ "Add to Cart": "Buy" }` |

- The icon of the browser tab is "Favicon Icon" from Content > Design > Configuration. Without it `favicon.svg` of the theme is used.
- Pictures, fonts and scripts of a theme are in `public/themes/my-shop`; in a template `{{ App\Theme::url('img/banner.jpg') }}` finds them.
  `css/store.css` and `js/store.js` there replace the ones of the store.
- If your templates have Tailwind classes that the default theme does not use, make a CSS file of your own:
  `STORE_THEME=my-shop npx tailwindcss@3.4 -i themes/laragento/css/store.css -o public/themes/my-shop/css/store.css --minify`
- `themes/forest` is a small example: other colors, a logo and one text.
- After an update compare the templates that you have copied with the new ones, as with themes of Magento.

## Your own code

None of these ways edits a file of the store. Take the first one that is enough.
**[Extending the store](docs/extending.md)** is the document for developers: a whole module step by step, all events, and what to do when something does not work.

| You want to | Do |
|---|---|
| Add something to a page | Put a file into a [slot](#slots) |
| Change a template | Copy it into your [theme](#themes) |
| Do something after a purchase, a login or a review; change prices or delivery; refuse an order | Listen to an [event](#events) |
| Change a class | Extend it: `php artisan laragento:override Prices` |

### Classes

Every class of the store and every module of Laragento can be replaced with yours, which extends it and has only what is different.

```
php artisan laragento:override Prices               # makes overrides/Laragento/Modules/Prices.php
php artisan laragento:override ProductController    # makes overrides/App/Http/Controllers/ProductController.php
php artisan laragento:override                      # the list of what is replaced
```

```php
// overrides/Laragento/Modules/Prices.php
namespace Overrides\Laragento\Modules;

use Laragento\Modules\Prices as Original;

class Prices extends Original
{
    public function many(array $ids, int $group = 0, float|array $qty = 1, int|string|null $store = null): array
    {
        return array_map(fn ($price) => $price + 1, parent::many($ids, $group, $qty, $store));
    }
}
```

It works everywhere: on the pages, in the cart, in orders and in the API. A file in `overrides/` needs nothing else. A class in a
package or in another folder is named in `config/overrides.php`, like `services.yaml` in Symfony and `preference` in Magento:

```php
return [
    Laragento\Modules\Prices::class => MyShop\Prices::class,
];
```

Your class can ask for others in its constructor, as usual in Laravel: `public function __construct(private Stock $stock) {}`.

### Slots

A slot is a place in a template: `@slots('product.price')`. Put `views/slots/product/price.blade.php` into your theme, and it is shown
there. It has all variables of the template around:

```blade
{{-- themes/my-shop/views/slots/product/price.blade.php --}}
<p>Or 3 payments of @money($product['price'] / 3)</p>
```

A package adds its own from a service provider, and several can be in one slot:
`app(\App\Slots::class)->add('product.price', 'my-package::payments');` or a function that returns HTML.

| Page | Slots |
|---|---|
| Every page | `head`, `page.top`, `footer`, `page.bottom`; the checkout has only `head` of them |
| Product | `product.title`, `product.price`, `product.form` (inside the form), `product.buttons`, `product.details`, `product.bottom` |
| Home | `home.bottom` |
| A product in a list | `card.photo`, `card.price` with `$item` |
| Category and search | `listing.top`, `listing.filters`, `listing.bottom` |
| Cart | `cart.item` (in every line), `cart.items`, `cart.totals`, `cart.bottom`, `minicart.bottom` |
| Checkout | `checkout.contact`, `checkout.delivery`, `checkout.payment`, `checkout.button` (all inside the form), `checkout.summary` |
| After the order | `order.success` with `$number` |
| Admin panel | `admin.customer`, `admin.product`, `admin.order`: on the page of a customer, a product or an order |
| Account | `account.menu`, `account.home`, `account.order` with `$order`, `login.form`, `register.form` |

Pages of products and categories are the same for everybody in the [cache](#cache), so do not write a name or a cart into their slots.
A field that you add to the checkout or to the registration is in `request()` of your listener.

### Events

Usual events of Laravel from `Laragento\Events`. Listen in `boot()` of `app/Providers/AppServiceProvider.php`:

```php
Event::listen(function (OrderPlacing $order) {
    if ($order->total > 5000) {
        throw new ModuleException('Call us to order for such a sum');   // no order, the customer sees the text
    }
});
Event::listen(function (DeliveryFound $found) {
    $found->methods['post_office'] = ['code' => 'post_office', 'title' => 'Post office', 'price' => 3.5];
});
```

| | |
|---|---|
| Before, a `ModuleException` refuses | `ProductAdding`, `OrderPlacing`, `CustomerRegistering` |
| Found, a listener may change it | `AddressesFound`, `PricesFound`, `TiersFound`, `CatalogFound`, `TotalsCounted`, `DeliveryFound`, `PaymentsFound` |
| Cart | `ProductAdded`, `CartUpdated`, `CouponChanged` |
| Order | `OrderPlaced`, `OrderPaid`, `OrderCanceled` |
| Customer | `CustomerRegistered`, `CustomerLoggedIn`, `CustomerChanged`, `WishlistAdded`, `NewsletterChanged`, `ReviewAdded` |

The API sends the same events. After a change of a listener for `PricesFound` clear the cache; filters and sorting by price still use
the price index of Magento. An order that is made in Magento itself sends nothing here.

### Modules

A larger feature is a package of Composer in the folder `modules/`, with its own classes, routes, config, migrations, templates, translations and
tests. The store comes with `modules/b2b`, `modules/balances` (gift cards, store credit, points), `modules/shopping-lists` and
`modules/one-click` (an order by a phone number, the shop calls back), `modules/nova-poshta` (delivery to a branch of Nova Poshta, cash on delivery), `modules/blog` (a blog with a visual editor),
[`modules/graphql`](modules/graphql/README.md) (the questions of Magento's GraphQL).
The store has a "path" repository for `modules/*` in `composer.json`, so a module is installed and removed as
any other package, and its provider is found by Laravel itself:

```
composer require genaker/laragento-b2b:@dev     # then: php artisan migrate
composer remove genaker/laragento-b2b           # its tables stay
# the same with genaker/laragento-balances, genaker/laragento-shopping-lists and genaker/laragento-one-click
```

The store does not know its modules. A module uses the same things as your own code, in its provider:

| | |
|---|---|
| Features for `STORE_ENTERPRISE` | Add the names to `enterprise.features` and words for several to `enterprise.groups` of the config, in `register()` |
| Events and slots | `Event::listen(...)` and `Slots::add(...)`, as above |
| A page that must not be shown, or not be cached for others | Listen to `App\Events\PageAsked`: set `$asked->answer`, or mark the request as `personal` |
| Pages that are the same for everybody, in the cache of whole pages | Add the names of the routes to `config('store.cached_routes')` in `register()`, and `Cache::make()->tag('my-tag')` while the page is made, to clean them later |
| An own part of `sitemap.xml` | Listen to `App\Events\SitemapAsked` |
| Routes | In `$this->app->booted(...)`, in the group `web`: they come after the ones of the store, and a route with the same address replaces it |
| Templates | `View::addLocation(...)`: a theme can have its own copy of each |
| Tables of the admin panel | Add the classes to `admin.grids` of the config |
| Translations, migrations | `loadJsonTranslationsFrom()` and `loadMigrationsFrom()` of Laravel |
| Config | Its own file in the module, see below |
| Tests | A test suite in `phpunit.xml`; `vendor/bin/phpunit --testsuite Store` runs only the store |

`Laragento\B2B\B2BProvider` is the example of all of it.

#### Config of a module

Every module keeps its settings in its own folder, and the store has none of them:

| Module | Its config | Read as |
|---|---|---|
| B2B | `modules/b2b/config/b2b.php` | `config('b2b.min_order')` |
| Gift cards, store credit, points | `modules/balances/config/balances.php` | `config('balances.points.worth')` |
| Shopping lists | no settings | |
| One-click order | `modules/one-click/config/one-click.php` | `config('one_click.contact')` |
| Nova Poshta, cash on delivery | `modules/nova-poshta/config/nova-poshta.php` | `config('nova_poshta.price')` |
| Blog | `modules/blog/config/blog.php` | `config('blog.per_page')` |
| GraphQL | `modules/graphql/config/graphql.php` | `config('graphql.depth')` |

The provider of the module joins its file to the config of the application with `mergeConfigFrom()` of Laravel, in `register()`:

```php
$this->mergeConfigFrom(__DIR__.'/../config/b2b.php', 'b2b');
```

To change a setting do not edit the module. Most settings are read from `.env` (`STORE_MIN_ORDER`, `STORE_POINTS_WORTH`). For the others make
a file with the same name in `config/` of the store, with only the keys that are different: what the store has wins, the rest comes from the module.
The keys of the first level are joined: a key with a list inside, as `points`, is taken whole from the store.

```php
// config/b2b.php of the store
return ['deliveries' => ['post_office' => 'Post office']];
```

The names for `STORE_ENTERPRISE` are joined the same way: `config/enterprise.php` of the store has an empty list `features`, and every module
adds its own names, and its words for several of them to `groups`:

```php
config(['enterprise.features' => [...config('enterprise.features'), 'shopping-lists']]);
```

So a feature can be switched on only when its module is installed.

## Inside

| | |
|---|---|
| `app/Shop.php` | The visitor: customer, cart, language, currency |
| `app/Pages` | A product and a category: what the template needs. `app/Listing.php` has the filters, the sorting and the page of a list |
| `app/Pictures.php`, `app/Widgets.php`, `app/Head.php` | Smaller pictures, widgets of the admin panel, tags for search engines |
| `app/OnlinePayment.php` | The way to the page of a payment provider and back |
| `app/Http/Controllers` | Short classes, one for each part of the store. The logic is in `Laragento\Modules` |
| `themes/laragento/views` | Blade templates of the default [theme](#themes) |
| `themes/laragento/css`, `tailwind.config.js` | Tailwind CSS. The finished file is in `public/css`, so Node.js is needed only when you change the design |
| `public/js/store.js` | A little JavaScript with [Alpine](https://alpinejs.dev) |

A page needs 7 KB of CSS and 13 KB for its font, [Onest](https://github.com/googlefonts/onest) under the Open Font License. The Cyrillic letters are another 9 KB, loaded only when a page has them.

After a change of the classes in the templates:

```
npx tailwindcss@3.4 -i themes/laragento/css/store.css -o public/css/store.css --minify
```

## Pages and blocks of the admin panel

The pages from Content > Pages open at their addresses, also the home page and "404 Not Found". A block goes into any template with one line:

```blade
<x-block id="footer_links_block" />
```

What Content > Widgets puts on a page is shown in the places `content.top`, `content`, `content.bottom`, `cms_footer_links_container` on all pages, `sidebar.main` in a category and `customer.login.container` on the login page. For a place of your own:

```blade
<x-place name="my.place">this is shown when nothing is there</x-place>
```

## Payments

Stripe, PayPal, Square, Braintree, Authorize.Net, Flitt, WayForPay and a bank account, all in `config/payments.php` and `.env`; Magento needs no settings and no modules for them.

```
PAYMENTS=stripe,paypal,bankaccount
STRIPE_SECRET=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
```

To try it without a registration: `PAYMENTS=flitt`, `FLITT_MERCHANT=1549901`, `FLITT_SECRET=test`, and the card 4444 5555 1111 6666.

| | Keys | Messages (webhook) to `https://your-store/api/payments/...` |
| --- | --- | --- |
| Stripe | [API keys](https://dashboard.stripe.com/test/apikeys) | `stripe/webhook`: `checkout.session.completed`, `.async_payment_succeeded`, `.async_payment_failed`, `.expired` |
| PayPal | [Apps & Credentials](https://developer.paypal.com/dashboard/applications/sandbox); `PAYPAL_TEST=false` is for real money | `paypal/webhook`: `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `.DECLINED`, `.PENDING` |
| Braintree | [the first page of its panel](https://sandbox.braintreegateway.com); `BRAINTREE_TEST=false` is for real money | not needed, it answers at once |
| Square | [Developer Console](https://developer.squareup.com/apps): the access token; `SQUARE_TEST=false` is for real money | `square/webhook`: `payment.updated` |
| Authorize.Net | [Account > API Credentials & Keys](https://sandbox.authorize.net); `AUTHORIZENET_TEST=false` is for real money. The store must have https | not needed, it answers at once |
| Flitt | its panel | the address goes with every payment |
| WayForPay | [the settings of your store](https://wayforpay.com): Merchant login and Merchant secret key | the address goes with every payment |

A message is needed when the customer pays and closes the browser. Without it the order learns about the money when it is asked again: by
the scheduler, which also cancels the orders that nobody has paid for in `PAYMENTS_MINUTES`. Put it in cron: `* * * * * php artisan schedule:run`.

The e-mail about an order goes out after the payment. An order from a bank account is "Pending" at once; end it with
`php artisan laragento:payments:confirm 000000042 ACH-1` or `laragento:payments:decline`, or in PHP, see the main README.

## E-mail

Letters are written to `storage/logs` until you set `MAIL_MAILER` in `.env`, see [Laravel](https://laravel.com/docs/mail). The e-mail about an order has the
settings of Magento, Stores > Configuration > Sales > Sales Emails: whether it is sent, the sender, the copies and the template. It leaves after the page is
shown, and a mistake of the mail server never stops an order. With "Asynchronous sending" it is sent by Magento.

All letters, about orders and with a link for a new password, are sent in one of two ways:

| `STORE_EMAIL_QUEUE` | |
|---|---|
| `false`, the usual one | At once. Nothing else has to run |
| `true` | By the queue, within a minute. What the mail server has not taken is sent again: in a minute, then after five more and half an hour; an order also after two hours |

For the queue run `php artisan laragento:tools:install` once and have the [scheduler](https://laravel.com/docs/scheduling#running-the-scheduler) in cron. It does the
work every minute, so no `queue:work` has to run all the time. The queue is in the file `storage/app/tools.sqlite`; if you have Redis, set `QUEUE_CONNECTION=redis` and
start the worker yourself. When the queue cannot take a letter, it is sent at once.

## Search

The store finds products where Magento does (`STORE_SEARCH=auto`):

| Magento searches in | The store |
|---|---|
| Elasticsearch or OpenSearch | asks the same index, the one that Magento fills; nothing new is indexed |
| [Postgres Search](https://github.com/Genaker/postgento-search) | reads its index in the database |
| something else, or the server does not answer | reads the texts of the catalog from the tables, on MySQL and PostgreSQL |

The index is the work of Magento. When Magento has not filled it — the indexer of Magento is switched off, or the catalog is changed in another way —
the store does it:

```bash
php artisan laragento:search:reindex              # all store views
php artisan laragento:search:reindex --store=default --store=2
```

It writes the same index with the same fields as `bin/magento indexer:reindex catalogsearch_fulltext`, so Magento reads it too, and puts it in the place
of the old one only when it is full. In PHP: `ElasticIndexer::make()->reindex('default')`, see the library.

Only the found products come from the index: the filters, the prices and the stock are read from the tables, so they are as fresh as on a category page
(the filters too can come from the index, see `STORE_LISTS` below).
`STORE_SEARCH=database` always reads the tables. `STORE_SEARCH_ADDRESS=http://opensearch:9200` is for a server that the store sees at another
address than Magento does.

`STORE_LISTS=search` takes the products of a category and of search, their order, and the counts of the filters from the same index of
Magento with one request, so the database does less. The lists are as fresh as that index. The tables are read when the server does not answer,
when the index is empty, for the order by newest, for pages deeper than 10,000 products, and for customers with an own catalog (B2B). The counts
can differ a little from the tables: Magento also counts the products inside grouped products and bundles. Prices and stock on the cards are
always read from the database.

On PostgreSQL `STORE_LISTS=json` needs no search server: the options that the filters count come from the JSON index of the Magento module
[Genaker_PgFlatIndex](https://github.com/Genaker/postgento-flat-index), where every variant of a configurable product has a row of its own. Triggers
write it when a product is saved, so the counts are always current and the same as from the tables, also for customers with an own catalog.
Without the module, or on MySQL, the tables are read.

For categories with hundreds of configurable products also switch on **Index the Options for Filters** in the module
(`bin/magento config:set catalog/frontend/product_json_filters 1`, then `cache:flush` and `indexer:reindex catalog_product_json`). It keeps the options of all enabled variants
in one row of the main product, so a category with 1,500 of them is counted from 1,500 rows instead of 20,000. That row also names the enabled variants of the product, so the cards of the list do not ask for them with one more query.

## Search engines

`/sitemap.xml` has the pages, categories and products of the language with the frequency and priority from Catalog > XML Sitemap; a big catalog is in several files.
`/robots.txt` is the text from Content > Design > Configuration. Every language has its own address for robots, for example `/?___store=de`.

## API for a headless frontend

Everything is also JSON at `/api`, and a page of any website may ask for it. All requests are described at `/api/docs` with Swagger UI, where
each one can be tried, and at `/api/openapi.json` for programs. Swagger UI is loaded from a CDN; `STORE_API_DOCS=false` switches both off.

A product, a category or its filters are one request each:

```
curl 'http://localhost:8000/api/products/sku/MH01?include=all'                  # the product, photos, sizes and colors, related products
curl 'http://localhost:8000/api/products/sku/MH01?fields=price'                 # only the price
curl -g 'http://localhost:8000/api/categories/14?include=products&filter[color]=49&page=2'  # the category, its products and filters
curl -g 'http://localhost:8000/api/categories/14/filters?filter[color]=49'      # only the filters
curl 'http://localhost:8000/api/page/men/tops-men/jackets-men.html?include=all' # what is at this address of the shop
```

The cart, the checkout, the login and the account are there too, see [all addresses](../README.md#json-api). To allow only your own
website, run `php artisan config:publish cors` and write it to `allowed_origins`.

One address may send 300 requests in a minute. A frontend with a server of its own, as Next.js or Nuxt, asks for all visitors from one
address: give it more with `STORE_API_LIMIT`, `0` is without a limit. Login, registration, reviews, the newsletter and the contact form have
their own smaller limits, each with its own counter.

Behind a load balancer or a CDN write its addresses, or `*`, into `STORE_PROXIES`. Without it every visitor has the address of the proxy,
and the limits and the lock after wrong passwords count for all visitors together.

With "Require Emails Confirmation" in Magento a new account gets a letter with a link and can log in after it is opened; the API answers
`202` without a token. `color=49` is a filter only for an attribute of the filters, so `utm_source` and the like in an address do no harm;
`filter[nothing]=1` is still an error.

## Connection to the database

`DB_PERSISTENT` in `.env` keeps the connection open for the next request.

| Value | What it does |
|---|---|
| empty | on for PostgreSQL, off for MySQL |
| `true`, `false` | on or off for any database |

PostgreSQL starts a process for every new connection, MySQL does not, so only PostgreSQL gains from it. Every PHP process keeps one
connection: `max_connections` of the database must be larger than `pm.max_children` of PHP-FPM on all servers together. When there are more
of them, set `DB_PERSISTENT=false` and put PgBouncer in front of the database. A transaction that a broken request has left open is taken back by PHP.

## Cache

`STORE_CACHE` in `.env` lists the types that are on. They are kept where Laravel keeps its cache. **Take Redis for a live store**: `CACHE_STORE=redis`,
`REDIS_HOST` and the PHP extension `redis`. All cards of a page come with one request, old entries go away by themselves, and all servers share one cache: what one
clears is cleared for all. It can be the same Redis that Magento uses: the store keeps its cache in database 10 (`REDIS_CACHE_DB`), and sessions and
the queue, when they are in Redis, in database 11 (`REDIS_DB`), so `cache:flush` of Magento does not empty them and `cache:clear` of the store does
not touch Magento. Without Redis the cache is in files (`storage/framework/cache/data`), so that the store starts without anything else: good for
development and for one small server. A file that nobody asks for again stays on the disk until `php artisan cache:clear`.

Tags work the same in both. Every entry has its tags and the time when it was made in it. Clearing a tag deletes no entries: one more entry, `cleared`, remembers
when each tag was cleared, and an entry that is older than its tag is not used and is made again.

| Type | What is in it |
|---|---|
| `config` | Settings, languages, currencies. A change of a setting is seen at once |
| `data` | The menu, and the attributes of the filters with their options, names and swatches. Which products have which value is always read from the database |
| `FPC` | Ready pages: home, products, categories, texts. Every customer group, language and currency has its own |

The type `data` also keeps CMS pages, blocks and widgets whole: their texts and the products inside them, with prices and stock. A product
there is new when Magento says that it has changed (see below) or after `STORE_CACHE_SECONDS`; they are the same for everybody of a customer group, so a customer
with own prices (B2B) sees those on the page of a product. `STORE_CACHE_CMS_PRODUCTS` changes it: `all` is this, `not-personal` reads the products of a block
each time for a customer with own prices or an own catalog, `none` for everybody. The page of a category is always read from the database.

The page of a product is kept in another way (`STORE_CACHE_PRODUCTS=version`): what the product is — its texts, attributes, pictures, variants,
options and related products — is kept, and each page asks with one short query whether it was saved since: the time of the last save of the product,
of the products inside it, and its rating. Its related products are not kept in it: they are the cards below. Not saved: it comes from the cache; saved: it is read again at once.
On PostgreSQL the attributes themselves can come from the JSON index (`STORE_PRODUCT_DATA=json`, the Magento module
[Genaker_PgFlatIndex](https://github.com/Genaker/postgento-flat-index)): one document for a product, which triggers write when the product is saved.
Without the index, or before it is built, the attribute tables are read. After the module is switched off or the index has got other attributes,
run `php artisan cache:clear`.

Prices and stock are never kept. One more call reads them for the product, its variants and its related products and puts them in, so a new price,
an order or the own price of a customer is there at once. A change written straight into the database without the time of the save is seen after
`STORE_CACHE_SECONDS` or `php artisan cache:clear`. The cards of products in lists (categories, search, CMS blocks) are kept the same
way, with the rating, one entry for a product: the cache is asked for all cards of a page with one request (`MGET` of Redis), one query says which products
were saved or got a review since, and only those are read again. Which products a list has, its filters and its order are always read from the database.
Nothing of a customer is in these entries, so customers with own prices or an own catalog (B2B) read them too.
`STORE_CACHE_PRODUCTS=none` reads everything each time. A text that is saved in the admin panel of Magento is shown at once: one short query a page
looks whether something has changed. A visitor without a login and without a cart costs no query for a customer or a cart.
The lines of a cart (the small cart of each page) are kept until the cart changes, here or in Magento; the sums and the stock of the checkout are counted each time.

The admin panel of the store uses only the type `config` (settings, websites, currencies: they are checked for a change with each request). It takes no data
and no pages from the cache and puts none there, so it shows what is in the database; what it clears is cleared for the storefront.

`STORE_CACHE=config,data` is without ready pages, an empty value is without everything. The name of the customer, the cart and the token of
the forms are never kept. Search, filters, the cart and the checkout are counted each time. The header `X-Laragento-Cache` says `HIT`, `MISS` or `SKIP`.

### The page of a guest and `/parts`

A guest in the main store view with its currency gets a kept page that is the same for everybody, byte for byte: the header and the cart
are the ones of a new visitor and the forms have no token. What belongs to the visitor comes with one request of the browser, `/parts`
(Magento calls it customer sections): the token, the cart, the wish list, the comparison, the name and a message. See `PartsController`
and "parts" in `public/js/store.js`.

- A new visitor gets no session and no cookie while he only looks at pages; also the stock, the swatches, the search hints and the
  pictures begin none. The browser does not ask `/parts` either.
- The session begins with the first thing that needs it: a cart, a login, a form. The browser asks `/parts` before it sends the first form,
  and then once for every kept page.
- Who has a session gets the cookie `store_visitor`, which JavaScript can read: `guest`, or `own` for a customer and for another store
  view or currency. Those have pages of their own, kept by customer group as before, with their parts already inside. `own` is also said
  for one page when a message or the mistakes of a form are waiting for it.
- `STORE_PARTS=all` gives the customers of a group one page too, with the parts from `/parts` as for a guest. The cookie `X-Magento-Vary`
  (the name Magento uses for the same thing) says then which customer group, store view and currency it is. It is signed: with a made up
  one the page is made for this visitor and given to nobody else. Customers with own prices or an own catalog (B2B) never share a page.

### A kept page without Laravel

A page that is the same for many visitors is answered in the first lines of `public/index.php`, before Laravel and even the autoloader
start: `App\EarlyPage` reads it from the cache with its own connection to Redis, already compressed. It is the way of
[FastFPC](https://github.com/Genaker/FastFPC), our module for Magento. The header says `X-Laragento-Cache: HIT early`, and
`Server-Timing` how long it took. Clearing by tags, `PURGE` and `STORE_CACHE_SHARED` work for these pages too.

One product page of the demo store with 8 parallel visitors, on a Mac with 8 PHP processes:

| | One page | Pages a second |
|---|---|---|
| Kept page through Laravel | 17 ms | about 400 |
| Kept page without Laravel | 0.95 ms | about 4,700 |

Nginx and Varnish, measured inside Docker and so not in the same conditions, answer in about 0.3 ms. A visitor does not feel this
difference, so most stores need neither of them.

- It works with the cache in files and in Redis (the PHP extension `redis`). With another cache Laravel answers, as before.
- Once a minute one request goes to Laravel, which looks whether the settings have changed. So a changed setting is seen by guests after a
  minute at most, and at once after `php artisan cache:clear`.
- `STORE_CACHE_EARLY=false` switches it off. If you have your own `public/index.php`, copy the lines about `EarlyPage` into it.

### Cloudflare or Varnish in front of the store

Because the page of a guest has no cookie and nothing of the visitor, a cache in front of the store can keep it. `STORE_EDGE_SECONDS=600`
makes these pages say so:

```
Cache-Control: public, max-age=0, s-maxage=600, stale-while-revalidate=30
Cache-Tag: cat_p_12,cat_c_4,cms_b_footer,...
```

Other answers (a customer, the cart, the checkout, `/parts`) stay private. In Cloudflare two things are set:

- a cache rule that makes HTML eligible for the cache, because Cloudflare keeps no HTML by itself;
- in the same rule, bypass when the cookie says that the visitor has own pages: `http.cookie contains "store_visitor=own"`.
  Without it a customer would get the page of a guest.

`Cache-Tag` has the tags of Magento, so the page can be cleared at Cloudflare by tag. The own tags of the store go there with the names
by which Magento clears them: the menu is `cat_c`, what depends on the stores is `website`, `store_group` and `store`.

- **Cloudflare Pro and above:** install [Genaker/Cloudflare-Magento](https://github.com/Genaker/Cloudflare-Magento) in Magento. It is
  a fork of the official Cloudflare plugin: what Magento clears in its cache, it clears at Cloudflare by the same tags, one request for
  one save. `STORE_EDGE_SECONDS` can be long then.
- **Cloudflare Free:** the same module with its setting "Cloudflare plan" on Free. It stays inside the 5 requests a minute that
  Cloudflare allows: inside the limit it clears by tags, and when more has changed it clears all pages with one request. Without the
  module, keep `STORE_EDGE_SECONDS` short (30 to 60) and let `STORE_EDGE_STALE_SECONDS` show the old page while a new one is made.

**Varnish:** take [deploy/varnish.vcl](deploy/varnish.vcl), write the addresses of the store and of Magento into it, and set
`STORE_EDGE_SECONDS=86400`. It keeps the pages of guests and, with `STORE_PARTS=all`, of every customer group, and Magento clears
them by tags with the same `PURGE`. Three things to know:

- the tags of a big category are long, so start it with `-p http_resp_hdr_len=64k -p http_resp_size=96k -p workspace_backend=256k`;
- in `--http-cache-hosts` of Magento write the store **before** Varnish. The other way round Varnish could take the old page from the store once more;
- write the address of Varnish to `STORE_PROXIES`, so that the store sees the address of the visitor.

**Fastly:** `STORE_EDGE_FOR=fastly` sends the tags as `Surrogate-Key` with the short names by which the
[module of Fastly for Magento](https://github.com/fastly/fastly-magento2) clears (`p12`, `c4`). In the VCL of Fastly put these two snippets.
This follows its documentation and was not tried with a real account:

```
# recv
if (req.http.Cookie:store_visitor == "own" && !req.http.Cookie:X-Magento-Vary) { return(pass); }
# hash
set req.hash += req.http.Cookie:X-Magento-Vary;
```

**The cache of nginx** (`fastcgi_cache`) works with `STORE_EDGE_SECONDS` too, but the free nginx cannot clear by tags: keep the seconds short.

A cookie of somebody else, such as the ones of an analytics script, changes nothing: only the session cookie of the store,
`store_visitor` and `X-Magento-Vary` are looked at.

Pages have the tags of Magento, so Magento can clear exactly what was changed in its admin panel. Nothing is installed in Magento for
this: its own module for Varnish (`Magento_CacheInvalidate`) sends the tags of whatever was saved, with the HTTP method `PURGE`, and the
store answers as a Varnish would and clears its own cache, wherever that is kept (Redis on any server, or files). So when this store is
the storefront, choose Varnish in Magento, also when there is no Varnish at all:

```
bin/magento setup:config:set --http-cache-hosts=shop.example.com:80
# and Stores > Configuration > Advanced > System > Full Page Cache > Caching Application: Varnish Cache
```

This switches off only the cache of ready pages of Magento itself, which nobody visits then. The rest of its cache (configuration, blocks,
collections) works as before, so its admin panel is not slower. If customers still see the storefront of Magento too, and it has no real
Varnish, its pages would lose their cache: put a Varnish in front of it and list both hosts.

**Or the store keeps its cache inside the Redis cache of Magento**, `STORE_CACHE_SHARED=true`. Then nothing is sent at all: every entry
of the store is written there the way Magento writes its own, under the same tags, and when Magento clears a tag it deletes the
entries of the store too. This needs no Varnish setting, so Magento can keep its own storefront and its own page cache.

| | `PURGE` (above) | `STORE_CACHE_SHARED=true` |
|---|---|---|
| Needs | Varnish chosen in Magento, the address of the store | The Redis of Magento, the database and the prefix of its cache of pages |
| The cache of the store | Anywhere: any Redis, or files | Only in the Redis of Magento |
| A saved product, category (also a new or a deleted one: the whole menu), CMS page or block, store | Cleared | Cleared |
| A review or a rating (the names of the stars) | Cleared | Cleared in the cache of pages of Magento; in its general cache after `STORE_CACHE_SECONDS` |
| `cache:flush` of Magento | Does not touch the store | Empties the cache of the store too |

Magento has two caches in Redis. Its cache of pages (`page_cache`, the built-in "Full Page Cache", database 1 as a rule) hears about
everything that is saved, also a review and a rating. Its general cache (`default`, database 0) hears only about products, categories, CMS
and stores. So the store takes the first one when Magento has it switched on in Redis, and the second one otherwise.

With `MAGENTO_ROOT` the server, the database, the prefix and the format are read from `app/etc/env.php`. Without it the server is
`REDIS_HOST`, and `STORE_CACHE_SHARED_PREFIX` (`id_prefix` of `cache/frontend/default` in `env.php`), `STORE_CACHE_SHARED_DB` (the database of the cache of pages, or 0)
and `STORE_CACHE_SHARED_FORMAT` say the rest: `symfony` for the new cache of Magento (keys like `cache:tags:...`), `zend` for the older
one (keys like `zc:ti:...`). Both ways can be on together. `REDIS_CACHE_DB` is not used then; sessions stay in `REDIS_DB`.

Write the address of the server of Magento to `STORE_PURGE_FROM`. This needs nginx or Apache: `php artisan serve` does not know the method
`PURGE`. If Magento has a real Varnish too, list both hosts, separated by a comma. By hand:

```
php artisan laragento:cache:clean                        # everything
php artisan laragento:cache:clean FPC                    # all pages
php artisan laragento:cache:clean FPC --tag=cat_p_12     # the pages with this product; cat_c_4 is a category, cms_p_2 a page
php artisan laragento:cache:clean --tag=cat_p_12         # this product in all types
php artisan laragento:cache:status
```

Magento also says when a rating is saved (`review_block`: the names of the stars are read again) and when a website, a store or a store
view is saved (`website`, `store_group`, `store`: the list of stores and the root category are read again).

What nobody has cleared is counted again after an hour, `STORE_CACHE_SECONDS`. That is also so for what is written into the database
without Magento, such as imported reviews: clear the cache after it.

### Commands

| Command | |
|---|---|
| `php artisan laragento:cache:clean` | The cache of the store: everything, a type, or a tag |
| `php artisan laragento:cache:status` | What is cached and where |
| `php artisan cache:clear` | Laravel's own command: empties the whole cache, also in Redis if it is there |
| `php artisan laragento:override Prices` | A file for your version of a class |
| `php artisan laragento:payments:confirm`, `laragento:payments:decline` | A payment without a provider |
| `php artisan laragento:payments:waiting`, `laragento:payments:expire` | Orders that wait for the money, and cancel those that waited too long |
| `php artisan laragento:emails:send shipment 000000012` | The e-mail about an order, an invoice, a shipment or a creditmemo that your own code has made, once |
| `php artisan laragento:tools:install` | Tables for the queue and Pulse |

## CAPTCHA

It is off until there are keys in `.env`. Take one of the two:

```
# Google, https://www.google.com/recaptcha/admin: version 2 with the checkbox "I'm not a robot"
RECAPTCHA_SITE_KEY=
RECAPTCHA_SECRET=
# or Cloudflare, https://dash.cloudflare.com > Turnstile
TURNSTILE_SITE_KEY=
TURNSTILE_SECRET=
```

- With the keys of both, `CAPTCHA=recaptcha` or `CAPTCHA=turnstile` chooses.
- `CAPTCHA_FORMS` is the list of forms: `login`, `register`, `forgot`, `contact`, `review` and `order` (an order without an account).
  `checkout` can be added, it is not there because it is one more step before a purchase.
- The script of Google or Cloudflare is loaded only when the visitor sees such a form, so a page of a product is not slower.
- When the service does not answer, the form is not accepted, and the visitor is asked to try again.
- For a form of your own: `<x-captcha form="my-form" />` in the template, `->middleware('captcha:my-form')` on the route, and `my-form` in the list.
- The keys are here and not in the admin panel. The API at `/api` has no CAPTCHA, only the limit of requests.
- After a change of the keys run `php artisan laragento:cache:clean FPC`.

## Admin panel

A small and fast panel for orders, invoices, customers and products. Products and customers of Magento are changed in the admin panel of Magento, which sees the
same data. What the store adds itself, such as gift cards and prices for one customer, is changed here.

On the page of an order an admin writes comments, for the shop or for the customer with a letter, chooses another status, holds and releases the order, cancels it, and presses
"The money has come" when a check, a transfer or a purchase order is paid: the order gets its invoice. Magento sees all of it as its own work.
Shipments and refunds are made in Magento.

It is off until it has an address in `.env`; then it is at `https://your-store/manage`:

```
STORE_ADMIN=manage
```

- **The names and passwords are the ones of Magento.** The key from `env.php` is not needed for them. Blocks after mistakes, the lifetime of passwords and of the visit
  are as in Stores > Configuration > Advanced > Admin > Security.
- **The roles are the ones of Magento** too (System > User Roles): who may not see customers there does not see them here.
- Codes of two-factor authentication are not asked for, even if Magento asks. So the password alone opens the panel: choose an address that is hard to guess, use
  `https://`, or let only your own network in.
- The tables are [Grid.js](https://gridjs.io) (MIT), and their fields are described as in [Mage Grid](https://github.com/Genaker/magento_gridjs) for Magento. The database
  filters, sorts and counts, so a big catalog is fine. The filters are in the address of the page: save it or send it to somebody.

| In a filter | What is found |
| --- | --- |
| `0000`, `%@example.com` | A text that begins with this; `%` is any text |
| `5`, `>100`, `<=20`, `10..20` | A number |
| `2026-12`, `>2026-12-01`, `2026-12-01..2026-12-05` | A date in the time zone of the store |

A table of your own is a class that extends `App\Admin\Grid` with a title, a resource of `acl.xml`, the fields and the query. Add it to `grids` in `config/admin.php`, and
its page `admin/{name}.blade.php` to your theme. To change a table of ours, extend it and put your class there instead.

## Gift cards, store credit, points, and B2B

Magento Open Source has none of them. Here they are parts of the store, with their own tables and pages in the admin panel; Magento needs no
extension. All are off until you name them in `.env`:

```
STORE_ENTERPRISE=gift-cards,store-credit,points,shopping-lists,b2b,order-approval,login-only,approval
```

```
php artisan migrate
```

The migrations make the tables `laragento_*` in the database of Magento, next to its own, and change none of them. `php artisan migrate:rollback` removes them.

| | For the customer | In the admin panel |
|---|---|---|
| `gift-cards` | A code in the checkout, for a part of the order or for all of it. The rest stays on the card | Gift cards: make one, send it by e-mail, change, disable, history |
| `store-credit` | A tick in the checkout, "My Balance" in the account | The button on the page of a customer |
| `points` | Earned when an order is complete, paid with as the store credit | The button on the page of a customer |
| `shopping-lists` | "My Shopping Lists": several lists with names. A product goes there from its page with the color, the size and the quantity, or the whole cart does. One button puts a list into the cart, with the prices of that day | |
| `one-click` | "Buy in one click" on the page of a product and in the cart: the customer leaves a phone or an e-mail, and the order is made without the checkout, with "Check / Money Order" of Magento as the way to pay. What is asked for is in `.env`, see `modules/one-click` | The order, with a comment "call the customer" and the contact |
| `nova-poshta` | The delivery "Nova Poshta, to a branch or a parcel locker": the customer chooses a city and a branch in the checkout from the list of the API of Nova Poshta; the branch is in the order. See [modules/nova-poshta](modules/nova-poshta/README.md) |
| `cash-on-delivery` | The way to pay "Cash On Delivery" of Magento (`cashondelivery`), for all deliveries or only for some (`STORE_COD_DELIVERIES`) |
| `blog` | A blog: posts with categories, tags and products, search, RSS, the sitemap; an admin writes the posts in the admin panel of the store with a visual editor and uploads pictures. The pages are in the cache of whole pages. See [modules/blog](modules/blog/README.md) |
| `graphql` | The questions of Magento's GraphQL that a storefront asks, at `/graphql`: products, categories, addresses, CMS, the cart, the login; with resolvers as in Magento, see [its page](modules/graphql/README.md) |
| `customer-prices` | Own prices on all pages, in the cart, in the order and in the API | Companies with their customers, baskets of products; prices on the pages of a customer, a company and a product, all together in "Customer prices" |
| `customer-catalog` | Products and categories that only some see | On the pages of a customer and a company, all together in "Customer catalog" |
| `quick-order` | "Quick Order": a SKU and a quantity in every line, copied from Excel or in a CSV file, go to the cart at once. Wrong lines stay in the field with the reason | |
| `min-order` | The cart says how much is missing to the smallest order, and the checkout refuses | The sum of a company, or the general `STORE_MIN_ORDER` |
| `company-addresses` | All customers of a company choose from its addresses at the checkout | On the page of a company; a supervisor changes them too |
| `payment-terms` | "Pay later by invoice" with the number of the purchase order, and the day until which it must be paid | Days and the credit limit of a company, and how much is not paid yet |
| `quote-requests` | "Ask for a better price" in the cart, "My Price Requests" in the account | Price requests: a price for each product and the last day, or no |
| `matrix` | "Order several at once" on the page of a product with sizes and colors: a table with a field for each of them, and one button | |
| `po-number` | A field in the checkout for the number of the order in the customer's own system | On the page of the order |
| `delivery-date` | The wanted day of delivery in the checkout, from tomorrow or from `STORE_DELIVERY_DAYS` days | On the page of the order |
| `company-methods` | Only the ways to pay and of delivery that the company has | Ticks on the page of a company |
| `shared-lists` | "My company sees this list" on a shopping list: colleagues look at it and put it into the cart. It switches on `shopping-lists` | |
| `units` | A choice of "Piece", "Box", "Pallet" on the page of a product, and "= 2 × Box" in the cart | On the page of a product, all together in "Units of sale" |
| `order-approval` | Orders of a company wait until its supervisor approves them | From which sum: of a company, or the general `STORE_APPROVAL_FROM` |
| `login-only` | A visitor sees only the login, the registration and the contact page | |
| `approval` | A request in place of the registration | Account requests: approve, reject, or make a customer without a request |

All of it is in four modules, packages of Composer in the folder `modules/`, see [Modules](#modules): `genaker/laragento-balances` (gift cards, store credit,
points), `genaker/laragento-shopping-lists`, `genaker/laragento-one-click`, `genaker/laragento-nova-poshta`, `genaker/laragento-blog` and `genaker/laragento-b2b`. The store works without them: `composer remove genaker/laragento-b2b` takes B2B away,
`composer require genaker/laragento-b2b:@dev` brings it back.

`b2b` is one word for `customer-prices`, `customer-catalog`, `quick-order`, `min-order`, `company-addresses`, `payment-terms`, `quote-requests`, `matrix`,
`po-number`, `delivery-date`, `company-methods`, `shared-lists` and `units`.
`login-only` and `approval` are always written apart, because they close the store, and `order-approval` too, because it stops orders.
Every module adds its features to the list `features` of the config `enterprise`.

Gift cards can be sold: make a virtual product in Magento and write its SKU into `STORE_GIFT_CARDS`. When the order is paid, the customer gets a card for the price of the product.

What is paid with a balance is a discount in the order, so invoices and refunds of Magento count only the money that is really paid. The
scheduler (`php artisan schedule:run` in cron) looks every five minutes at what was done in Magento: a canceled or fully refunded order gives
the balance back and takes its points, a complete one gives points. After a refund of a part of an order change the balance by hand.

### Prices for customers and companies

A customer can be in one company. A price is a sum, or a discount in percent from the price of the product in Magento. It is for one product, for a
basket, or for all products: "all products, 10%" makes the whole catalog cheaper for a company. For every product the first one that is there is used:

1. of the customer: for the product, then for a basket with it, then for all products;
2. of the company, in the same order;
3. of another company, if "Prices of another company" is chosen for this one. Only one step: that company's own "another company" is not looked at;
4. the usual price of Magento, with its groups, quantities, special prices and rules.

A basket is a group of products with a name: single ones, and whole categories with everything that is in them now.

- The usual price is used too when it is lower, as with "Customer Group Price" of Magento, so nobody pays more than a visitor.
- A price can start from a quantity: 1 for $20, 10 for $17.50 each.
- A price is for all websites or for one, as in Magento. The one of the website replaces the one of all websites with the same quantity. With more
  than one website there is a switcher above the lists.
- A price of a configurable product is for all its variants, and a variant can have its own.
- A price can have a first and a last day. On these days it replaces the same price without them, it is not a discount on top of it, and then the usual one
  is back: 10% always, 20% on 1–7 January, and 10% again on the 8th.
- Customers who have such prices get pages that are not from the cache of whole pages.
- Filters and sorting by price in a category use the price index of Magento, which knows only groups.

### Own catalog of a customer or a company

Products and categories can be hidden from everyone, a company or a customer, and shown to some of them again. The nearest one is used: of the
customer, then of the company, then for everyone; for the product, then for its deepest category. What is hidden is not in the menu, lists, search,
the sitemap and the API, its page is not found, and it cannot be bought.

### Orders of a company

- **The smallest order** is compared with the products, without delivery and taxes. Customers without a company have only the minimum of Magento.
- **Paying later** is the method "Purchase Order" of Magento. Only companies with days to pay see it. The credit limit counts the orders that are made so and not paid; press
  "The money has come" on the page of an order, or make its invoice in Magento, and its sum is free again.
- **A price request** is made from the cart. What the admin offers becomes a price of this customer, from the quantity that was asked for and until the last day, so it is on all
  pages, and the customer can buy at it several times in these days. It is in "Customer prices" too, and can be removed there.
- **An approval** keeps the order in Magento "On Hold", with its prices and its products. The supervisors get a letter. Approved, the order goes on; rejected, it is
  canceled. An admin can release it too. Orders of those who approve do not wait, and neither do orders of a company where nobody can approve. An order that must wait cannot be paid online.

- **Ways to pay and of delivery**: everything ticked is no rule, so what is added to the store later is there too. "Pay later by invoice" is not in the list, its days switch it on. A way of
  delivery from your own listener needs a line in `deliveries` of `config/b2b.php` (copy it from `modules/b2b/config/b2b.php`).
- **Units** are for people: the cart, the stock and the order have pieces, as in Magento, so a box of 12 is 12 pieces. The price of a unit is the price of one piece from that quantity.
  Units of a configurable product are for all its variants. In the API and in "Quick Order" quantities are pieces.
- **The history of an order** has all of it as comments: the number and the day of delivery, until when it must be paid, the units, and who approved or rejected the order. So the admin panel of Magento
  shows it too, without an extension.

### Roles in a company

| Role | Sees the orders of the company | Approves them | Orders | Adds and removes customers, chooses their roles, changes addresses |
|---|---|---|---|---|
| `supervisor` | yes | yes | yes | yes |
| `approver` | yes | yes | yes | |
| `buyer`, every new one | only the own ones | | yes | |
| `viewer` | yes | | | |

An admin chooses the role on the page of a company. All but a buyer have "My Company" in the account: the orders of the company, and for a supervisor also
a form to add a new customer, who gets a letter with a link to set the password, and a button to take one out of the company. Who is taken
out loses the prices of the company, and keeps the account. An admin does the rest: other supervisors, and people who have an account already.

### A closed store

With `login-only` a visitor is sent to the login, and the API shows no products and no categories without the token of a customer. Pages that everybody may see are
in `STORE_OPEN_PAGES=privacy-policy,about-us`. With `approval` nobody opens an account alone, not in the API either: the form sends a request, the store gets a letter
about it, and an admin opens it, corrects the fields, chooses the group and the company, and approves. The customer gets a letter with a link to set
the password, which works for seven days.

### CSV files

Companies, baskets, prices, the catalog and units have "Import" and "Export" in the admin panel. The same without it:

```
php artisan laragento:import customer-prices prices.csv
```

| List | Columns |
|---|---|
| `companies` | `company`, `email`, `role` |
| `units` | `sku`, `unit`, `qty`, `price` (of one piece) |
| `baskets` | `basket`, `sku`, `category`, `remove` |
| `customer-prices` | `name`, `sku`, `basket`, `qty`, `price`, `discount`, `website`, `from`, `to` (days, `2027-01-31`) |
| `customer-catalog` | `name`, `sku`, `category`, `show` (`yes`, `no`), `website` |

```
name,sku,qty,price
anna@example.com,24-MB01,1,19.90
ACME,24-MB01,10,17.50
ACME,24-MB04,1,
```

The name is the email of a customer or a company, and in the catalog `*` is everyone. In the prices the SKU `*` is all products. A category is its ID or its path, `Gear / Bags`. A row without a
value is removed, and what is not in the file stays. With one mistake nothing is saved, and the lines with mistakes are named. A file of Excel with `;` and
`17,50` is fine too.

An admin needs the right for cart price rules to see gift cards, for customers to see balances and companies, and for products to see prices.

In the API the prices work with the token of the customer; gift cards, store credit and points are only on the pages.

## Pulse and Telescope

Two panels of Laravel for the developer. They are off, and what is off is not even loaded.

| | Address | What it shows |
|---|---|---|
| [Pulse](https://laravel.com/docs/pulse) | `/pulse` | Slow pages and queries, errors, the cache, the queue, the server. It is made for a working store |
| [Telescope](https://laravel.com/docs/telescope) | `/telescope` | Every request with all its queries, their time and place in the code. It is for development, or for an hour when you look for a mistake |

```
# .env
STORE_TOOLS=pulse,telescope
STORE_TOOLS_USER=admin
STORE_TOOLS_PASSWORD=a-long-password

php artisan laragento:tools:install
```

- The browser asks for the name and the password. Without a password in `.env` nobody comes in, and after ten wrong ones the address waits a minute. Use `https://`.
- Their tables are in `storage/app/tools.sqlite`, or in the file of `STORE_TOOLS_DATABASE`. Nothing is added to the database of Magento. PHP needs `pdo_sqlite`.
- With `APP_ENV=local` Telescope keeps everything except passwords and payment details. With any other value it keeps no forms, sessions, letters, search words or
  values in queries. So set `APP_ENV=production` in a working store.
- Slow is a page over 500 ms and a query over 100 ms: `PULSE_SLOW_REQUESTS_THRESHOLD`, `PULSE_SLOW_QUERIES_THRESHOLD`.
- The scheduler measures the server every minute and deletes the records of Telescope after a day, `STORE_TELESCOPE_HOURS`. Pulse keeps a week.
- After a change of `STORE_TOOLS` run `php artisan optimize:clear` if you cache the configuration or the routes.

## Tests

```
composer test
```

They open the pages, buy products and change the language on the database from `.env`, a Magento shop with the sample data. Each test runs
in a transaction and takes back everything it wrote.
