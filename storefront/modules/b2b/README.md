# B2B for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md): companies with supervisors and roles, prices and catalogs of customers and companies,
quick order by SKU, the matrix of variants, units of sale, the smallest order, addresses, ways to pay and of delivery of a company, payment
terms, approval of orders, requests for prices, a store only for customers, and accounts by request.

```
composer require genaker/laragento-b2b:@dev
php artisan migrate
```

Then switch on what you need in `.env` of the store: `STORE_ENTERPRISE=b2b`, or single features such as `STORE_ENTERPRISE=customer-prices,quick-order`.
What is off does nothing. The features and the admin pages are described in the README of the store, in "Gift cards, store credit, points, and B2B".

| | |
|---|---|
| `src/` | The classes, `Laragento\B2B`. `B2BProvider` lists what listens to which event and what is put into which slot |
| `routes.php` | The pages of customers and of the admin panel |
| `config/b2b.php` | The settings. To change one, make `config/b2b.php` in the store with only that key: the store wins, the rest comes from here |
| `migrations/` | Only new `laragento_*` tables. No table of Magento is changed |
| `views/` | The templates; a theme can have its own copy of each, as `b2b/company.blade.php` |
| `lang/` | The translations |
| `tests/` | `vendor/bin/phpunit --testsuite B2B` in the store |

`composer remove genaker/laragento-b2b` takes the module away; its tables stay.
