<?php

$list = fn (string $name) => array_values(array_filter(array_map('trim', explode(',', (string) env($name, '')))));

$all = ['gift-cards', 'store-credit', 'points', 'shopping-lists', 'customer-prices', 'customer-catalog', 'quick-order', 'min-order', 'company-addresses',
    'payment-terms', 'quote-requests', 'matrix', 'po-number', 'delivery-date', 'company-methods', 'shared-lists', 'units', 'order-approval', 'login-only', 'approval'];
// one word for several of them; "login-only" and "approval" close the store and "order-approval" stops orders, so they are always written apart
$groups = [
    'b2b' => ['customer-prices', 'customer-catalog', 'quick-order', 'min-order', 'company-addresses', 'payment-terms', 'quote-requests',
        'matrix', 'po-number', 'delivery-date', 'company-methods', 'shopping-lists', 'shared-lists', 'units'],
    // what is offered is a price of the customer
    'quote-requests' => ['customer-prices', 'quote-requests'],
    'shared-lists' => ['shopping-lists', 'shared-lists'],
];

return [
    // what is on: from STORE_ENTERPRISE in .env, or write the names here instead. First "php artisan migrate"
    'on' => array_values(array_intersect($all, array_merge([], ...array_map(fn ($name) => $groups[$name] ?? [$name], $list('STORE_ENTERPRISE'))))),
    'gift_cards' => [
        // virtual products of Magento: who buys one gets a card for its price by e-mail
        'skus' => $list('STORE_GIFT_CARDS'),
        // days; 0 is without an end
        'days' => (int) env('STORE_GIFT_CARD_DAYS', 0),
    ],
    'points' => [
        // for one unit of the base currency that is paid
        'earn' => (float) env('STORE_POINTS_EARN', 1),
        // what one point is worth, in the base currency
        'worth' => (float) env('STORE_POINTS_WORTH', 0.01),
    ],
];
