# One-click order for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md). Next to "Add to Cart" there is "Buy in one click": the customer leaves a phone number
or an e-mail, and the order is made without the checkout. An admin calls back and agrees on the delivery and the payment.

```
composer require genaker/laragento-one-click:@dev
```

Then in `.env` of the store: `STORE_ENTERPRISE=one-click`. Without it nothing of the module is there. It has no tables of its own.

The order is a usual order of Magento, so the products are kept for the customer, and the admin sees it in the admin panel of Magento and in the
one of the store:

- The way to pay is a usual one of Magento, "Check / Money Order" (`checkmo`), also when it is off for the usual checkout. Nothing is added to
  Magento, so its admin panel works with the order as with any other: invoice, shipment, cancel.
- That it is a call to order is in a comment of the order: "One-click order: call the customer", with the name, the phone, the e-mail and the note.
- The address is the one of the shop from Stores > Configuration > General > Store Information, with the name and the phone of the customer: the
  admin changes it after the call. The delivery is the first one that the shop has for this address, or `STORE_ONE_CLICK_DELIVERY`.
- Without an e-mail of the customer the letter about the order comes to the sales e-mail of the shop, so somebody sees that a call is needed.
- The button on the page of a product puts the product into the cart and orders the whole cart; the cart page has the button too.

| `.env` | | Default |
|---|---|---|
| `STORE_ONE_CLICK_CONTACT` | What the customer leaves: `phone`, `email`, `both` (the two are needed) or `any` (one of the two is enough) | `phone` |
| `STORE_ONE_CLICK_NAME` | Ask for the name | `true` |
| `STORE_ONE_CLICK_COMMENT` | A field for a note, such as "call after 6 pm" | `true` |
| `STORE_ONE_CLICK_PLACES` | Where the button is: `product`, `cart`, or both | `product,cart` |
| `STORE_ONE_CLICK_PAYMENT` | The way to pay of the orders: `checkmo`, `banktransfer`, or `callorder` for an own one that Magento does not have | `checkmo` |
| `STORE_ONE_CLICK_TITLE` | Only for `callorder`: its name | `Call to order` |
| `STORE_ONE_CLICK_CHECKOUT` | Only for `callorder`: it is a way to pay in the usual checkout too | `false` |
| `STORE_ONE_CLICK_DELIVERY` | The code of the delivery, such as `flatrate_flatrate` | the first one |

The form has the CAPTCHA of the checkout when one is configured, and not more than 10 orders a minute come from one address.

| | |
|---|---|
| `src/` | `Laragento\OneClick`: `OneClick` checks the contact and places the order, `CallToOrder` is the own way to pay for `callorder` |
| `config/one-click.php` | The settings above; in the code `config('one_click.contact')` |
| `views/` | The button, the form; a theme can have its own copy, as `one-click/form.blade.php` |
| `tests/` | `vendor/bin/phpunit --testsuite OneClick` in the store |
