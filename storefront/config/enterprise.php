<?php

$list = fn (string $name) => array_values(array_filter(array_map('trim', explode(',', (string) env($name, '')))));

return [
    // what is on: from STORE_ENTERPRISE in .env, or write the names here instead. First "php artisan migrate"
    'on' => $list('STORE_ENTERPRISE'),
    // what there is to switch on. Here is what the store itself has; a module adds its own, see modules/b2b
    'features' => ['gift-cards', 'store-credit', 'points', 'shopping-lists'],
    // one word for several of them, also from the modules
    'groups' => [],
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
