# Shopping lists for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md): a customer keeps products in lists with names, such as "Office, every month", puts
a whole list into the cart, and makes a list from the cart.

```
composer require genaker/laragento-shopping-lists:@dev
php artisan migrate
```

Then in `.env` of the store: `STORE_ENTERPRISE=shopping-lists`. With the B2B module and `shared-lists` a list can be shown to the company.

| | |
|---|---|
| `src/` | The classes, `Laragento\ShoppingLists` |
| `routes.php` | The pages of the account |
| `migrations/` | Only new `laragento_*` tables. No table of Magento is changed |
| `views/` | The templates; a theme can have its own copy of each, as `lists/show.blade.php` |
| `tests/` | `vendor/bin/phpunit --testsuite ShoppingLists` in the store |

`composer remove genaker/laragento-shopping-lists` takes the module away; its tables stay.
