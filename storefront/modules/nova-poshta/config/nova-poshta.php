<?php

$list = fn (string $name, string $default) => array_values(array_filter(array_map('trim', explode(',', (string) env($name, $default)))));

// "nova-poshta" and "cash-on-delivery" in STORE_ENTERPRISE. To change something without .env, make config/nova-poshta.php in the store with only that key
return [
    // the API of Nova Poshta. The cities and the branches are given without a key; with your own key from the cabinet of Nova Poshta the limits are higher
    'url' => env('STORE_NOVA_POSHTA_URL', 'https://api.novaposhta.ua/v2.0/json/'),
    'key' => (string) env('STORE_NOVA_POSHTA_KEY', ''),
    // the name of the delivery in the checkout and in the order
    'title' => env('STORE_NOVA_POSHTA_TITLE', 'Nova Poshta, to a branch or a parcel locker'),
    // what the shop takes for the delivery, in the base currency. 0: the customer pays Nova Poshta on receipt, and the checkout says so
    'price' => (float) env('STORE_NOVA_POSHTA_PRICE', 0),
    // from this sum of the products the delivery is at the cost of the shop; 0 is never
    'free_from' => (float) env('STORE_NOVA_POSHTA_FREE_FROM', 0),
    // a table of prices by the sum of the products, "from the sum:price": "0:50,500:0" is 50 up to 500 and free from 500. With it the two keys above are not read
    'rates' => (string) env('STORE_NOVA_POSHTA_RATES', ''),
    // the countries of the address for which this delivery is offered
    'countries' => $list('STORE_NOVA_POSHTA_COUNTRIES', 'UA'),
    // what can be chosen: "branch" and "postomat" (a parcel locker)
    'types' => $list('STORE_NOVA_POSHTA_TYPES', 'branch,postomat'),
    // for "cash-on-delivery": the codes of the deliveries with which it can be chosen, such as novaposhta_warehouse; empty is with every delivery
    'cod_deliveries' => $list('STORE_COD_DELIVERIES', ''),
];
