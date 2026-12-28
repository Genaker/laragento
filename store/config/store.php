<?php

return [
    'root' => env('MAGENTO_ROOT'),
    'key' => env('MAGENTO_KEY'),
    'media' => env('MAGENTO_MEDIA_URL'),
    'website' => env('MAGENTO_WEBSITE'),
    'payments' => array_values(array_filter(explode(',', (string) env('STORE_PAYMENTS', '')))),
];
