# A store on Laravel and Laragento

A small online store that sells the products of your Magento 2 shop. It is a separate Laravel application: Magento does not have to
run, only its database is used. The products, prices, customers, carts and orders are the ones of Magento, and an order from here is
in its admin panel at once.

It is an example of what [Laragento](../README.md) can do. Take it as a start for your own storefront.

## Start

PHP 8.3 or newer with `intl`, and a Magento 2.4 with the database on MySQL, MariaDB or PostgreSQL ([PostGento](https://github.com/Genaker/postgento)).

```
git clone https://github.com/Genaker/laragento
cd laragento/store
composer install
# write the folder of your Magento to MAGENTO_ROOT in .env
php artisan serve
```

Open http://localhost:8000. When Magento is on another computer, `.env` has settings for the database, the key and the pictures.

**It writes to the database of the shop**: carts, customers, addresses, reviews and orders are real. Try it on a copy first.

## What is there

- Home page, text pages, blocks and product widgets from the admin panel
- Menu, categories with filters, sorting and pages; search with suggestions
- Products with a gallery, color and size swatches, related products and reviews
- Cart in a side panel and on a page, coupons and cart price rules
- Checkout on one page: contact, address, delivery and payment, with the taxes and the total counted at once
- Check / Money order and Bank transfer. "Credit card" is a demonstration: it is always declined, and the number never leaves the browser
- Registration, login with the passwords of Magento, orders that can be repeated, address book, wish list, newsletter, a link for a
  forgotten password
- Languages are the store views of Magento, as always: the switcher shows the views of the website, and a product opens at its address
  in the other language. The words of the pages are in `lang/`, there is English and Ukrainian; for German add `lang/de.json`
- Currencies from Stores > Currency, with their rates. The order is in the currency of the customer
- The same as JSON at `/api`, with the tokens of Magento, see [JSON API](../README.md#json-api)

Configurable and simple products can be bought. The other types, card payments and other delivery services stay in Magento.

## Inside

| | |
|---|---|
| `app/Shop.php` | The visitor: customer, cart, language, currency |
| `app/Http/Controllers` | Four short classes: pages, cart, checkout, account. The logic is in `Laragento\Modules` |
| `resources/views` | Blade templates |
| `resources/css`, `tailwind.config.js` | Tailwind CSS. The finished file is in `public/css`, so Node.js is needed only when you change the design |
| `public/js/store.js` | A little JavaScript with [Alpine](https://alpinejs.dev) |

A page needs 7 KB of CSS and 13 KB for its font, [Onest](https://github.com/googlefonts/onest) under the Open Font License. The Cyrillic letters are another 9 KB, loaded only when a page has them.

After a change of the classes in the templates:

```
npx tailwindcss@3 -i resources/css/store.css -o public/css/store.css --minify
```

## Tests

```
composer test
```

They open the pages, buy products and change the language on the database from `.env`, a Magento shop with the sample data. Each test runs
in a transaction and takes back everything it wrote.
