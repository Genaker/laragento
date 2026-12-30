# Nova Poshta and cash on delivery for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md) with two features that work together or one without the other:

- `nova-poshta`: a delivery "Nova Poshta, to a branch or a parcel locker". In the checkout the customer finds a branch or a
  parcel locker in a list that is searched while they type the number or the street. A city can be chosen first, also from a searched list:
  then only its branches are shown. Without a city the whole country is searched.
- `cash-on-delivery`: the way to pay "Cash On Delivery" of Magento (`cashondelivery`): the customer pays when the parcel comes.

```
composer require genaker/laragento-nova-poshta:@dev
```

Then in `.env` of the store: `STORE_ENTERPRISE=nova-poshta,cash-on-delivery`. What is off does nothing. The module has no tables of its own
and changes nothing in Magento.

## The delivery

- The cities and the branches come from the public API of Nova Poshta (`https://api.novaposhta.ua/v2.0/json/`, the methods `searchSettlements`
  and `getWarehouses`). It answers without a key; with `STORE_NOVA_POSHTA_KEY`, your key from the cabinet of Nova Poshta, the limits are higher.
- The browser asks the store (`/nova-poshta/cities?q=`, `/nova-poshta/branches?city=&q=`), and the store asks Nova Poshta, so the key stays on
  the server. The answers of Nova Poshta are kept in the cache of Laravel for a day.
- Only working branches are offered. `STORE_NOVA_POSHTA_TYPES=branch` leaves the parcel lockers out.
- An order with this delivery needs a branch; the store checks it with Nova Poshta again when the order is placed. Without it the customer reads
  "Choose a city and a branch of Nova Poshta". When Nova Poshta does not answer, the customer is told so and can choose another delivery.
- The order is a usual order of Magento with the delivery code `novaposhta_warehouse`. The branch is in the description of the delivery
  ("Nova Poshta: Львів, Відділення №1: вул. Городоцька, 359"), which the admin panels of Magento and of the store and the letters show, and in
  a comment of the order with the postcode of the branch. The address of the order is the one the customer wrote.
- The price: with `STORE_NOVA_POSHTA_PRICE=0` the shop takes nothing and the checkout says "By the tariffs of the carrier": the customer pays
  Nova Poshta on receipt. With a price the order has it as the delivery, and from `STORE_NOVA_POSHTA_FREE_FROM` of products it is free. `STORE_NOVA_POSHTA_RATES` is a table
  of prices by the sum of the products, after the discounts, in the base currency.
- The parcel itself (the waybill, "ТТН") is made by the admin in the cabinet of Nova Poshta; the module does not make it.

## Cash on delivery

- The name and the text for the customer are the ones of Stores > Configuration > Sales > Payment Methods > Cash On Delivery Payment of Magento.
  The method works in the store also when it is off in Magento.
- The order is "Pending" with the payment `cashondelivery`, which Magento knows: invoice, shipment and cancel work in its admin panel as usual.
- `STORE_COD_DELIVERIES=novaposhta_warehouse` lets it be chosen only with these deliveries; with another one the customer is asked to choose
  another way to pay. Empty is with every delivery.

| `.env` | | Default |
|---|---|---|
| `STORE_NOVA_POSHTA_KEY` | The API key of Nova Poshta, not needed | empty |
| `STORE_NOVA_POSHTA_TITLE` | The name of the delivery | `Nova Poshta, to a branch or a parcel locker` |
| `STORE_NOVA_POSHTA_PRICE` | What the shop takes for the delivery, in the base currency | `0` |
| `STORE_NOVA_POSHTA_FREE_FROM` | From this sum of the products the delivery is free; `0` is never | `0` |
| `STORE_NOVA_POSHTA_RATES` | A table of prices by the sum of the products, `from the sum:price`. `0:50,500:0` is 50 up to 500 and free from 500; `0:80,300:50,1000:0` has three steps. With it the two keys above are not read | empty |
| `STORE_NOVA_POSHTA_COUNTRIES` | The countries of the address with this delivery | `UA` |
| `STORE_NOVA_POSHTA_TYPES` | `branch`, `postomat` or both | `branch,postomat` |
| `STORE_COD_DELIVERIES` | The deliveries with which cash on delivery can be chosen | empty: all |

The same keys are in `config/nova-poshta.php` of the module (`config('nova_poshta.price')`); a file `config/nova-poshta.php` in the store with
only some of the keys changes them.

The fields of the checkout are the template `nova-poshta/checkout.blade.php`; a theme changes it with a file of the same name. The texts are
in `lang/uk.json`.

## Tests

`modules/nova-poshta/tests`, the suite `NovaPoshta` of the store: `vendor/bin/phpunit --testsuite NovaPoshta`. Nova Poshta is played by the
tests, nothing is sent to it.
