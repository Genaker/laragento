# Gift cards, store credit and points for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md). A gift card is bought as a virtual product of Magento and comes by e-mail; store credit
is given by an admin; points are earned with paid orders. All three pay for an order in the checkout, and the order in Magento shows it as a discount.

```
composer require genaker/laragento-balances:@dev
php artisan migrate
```

Then in `.env` of the store: `STORE_ENTERPRISE=gift-cards,store-credit,points`, or only some of them. What is off does nothing.
The settings `STORE_GIFT_CARDS`, `STORE_GIFT_CARD_DAYS`, `STORE_POINTS_EARN` and `STORE_POINTS_WORTH` are in `config/balances.php` of the module.
To change a setting without `.env`, make `config/balances.php` in the store with only that key: the store wins, the rest comes from the module.
The scheduler runs `laragento:balances:settle` every five minutes: it follows what was done with the orders in Magento (canceled, refunded, complete).

| | |
|---|---|
| `src/` | The classes, `Laragento\Balances`: `Balances` keeps the sums, `Credits` uses them in the checkout and follows the orders |
| `routes.php` | The checkout, the account and the admin panel |
| `migrations/` | Only new `laragento_*` tables. No table of Magento is changed |
| `views/` | The templates; a theme can have its own copy of each, as `enterprise/checkout.blade.php` |
| `tests/` | `vendor/bin/phpunit --testsuite Balances` in the store |

`composer remove genaker/laragento-balances` takes the module away; its tables stay.
