<?php

$list = fn (string $name, string $default) => array_values(array_filter(array_map('trim', explode(',', (string) env($name, $default)))));

// "one-click" in STORE_ENTERPRISE. To change something without .env, make config/one-click.php in the store with only that key
return [
    // what the customer leaves: "phone", "email", "both" (the two are needed) or "any" (one of the two is enough)
    'contact' => env('STORE_ONE_CLICK_CONTACT', 'phone'),
    // ask for the name
    'name' => (bool) env('STORE_ONE_CLICK_NAME', true),
    // a field for a note, such as "call after 6 pm"
    'comment' => (bool) env('STORE_ONE_CLICK_COMMENT', true),
    // where the button is: "product" (the page of a product) and "cart"
    'places' => $list('STORE_ONE_CLICK_PLACES', 'product,cart'),
    // the way to pay of these orders. A usual one of Magento: "checkmo" (Check / Money Order) or "banktransfer"; that it is a call to order is in
    // the comment of the order. Or "callorder": an own way to pay of this module with the name below, Magento itself does not have it
    'payment' => env('STORE_ONE_CLICK_PAYMENT', 'checkmo'),
    // only for "callorder": its name, as the admin sees it in Magento and the customer in the letter
    'title' => env('STORE_ONE_CLICK_TITLE', 'Call to order'),
    // only for "callorder": it is a way to pay in the usual checkout too
    'in_checkout' => (bool) env('STORE_ONE_CLICK_CHECKOUT', false),
    // the code of the delivery, such as "flatrate_flatrate"; empty is the first one that the shop has for its own address
    'delivery' => env('STORE_ONE_CLICK_DELIVERY') ?: null,
];
