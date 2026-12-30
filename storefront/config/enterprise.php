<?php

$list = fn (string $name) => array_values(array_filter(array_map('trim', explode(',', (string) env($name, '')))));

return [
    // what is on: from STORE_ENTERPRISE in .env, or write the names here instead. First "php artisan migrate"
    'on' => $list('STORE_ENTERPRISE'),
    // what there is to switch on: every module in modules/ adds its own
    'features' => [],
    // one word for several of them, also from the modules
    'groups' => [],
];
