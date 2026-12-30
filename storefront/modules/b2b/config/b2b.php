<?php

use Laragento\B2B\BasketFile;
use Laragento\B2B\CatalogFile;
use Laragento\B2B\CompanyFile;
use Laragento\B2B\PriceFile;
use Laragento\B2B\UnitFile;

// B2B; what of it is on is STORE_ENTERPRISE. To change something, make config/b2b.php in the store with only that key
return [
    // the lists that can be imported and exported as CSV
    'files' => [
        'companies' => CompanyFile::class,
        'baskets' => BasketFile::class,
        'customer-prices' => PriceFile::class,
        'customer-catalog' => CatalogFile::class,
        'units' => UnitFile::class,
    ],
    // for "min-order": the smallest order of a company without an own sum, in the base currency
    'min_order' => (float) env('STORE_MIN_ORDER', 0),
    // for "order-approval": from which sum an order of a company waits for its supervisor; 0 is every order. A company can have its own
    'approval_from' => (float) env('STORE_APPROVAL_FROM', 0),
    // for "delivery-date": how many days from today the first day is that a customer can choose
    'delivery_days' => (int) env('STORE_DELIVERY_DAYS', 1),
    // for "company-methods": ways of delivery that your own listener adds, code => title
    'deliveries' => [],
    // for "login-only": what a visitor sees too, such as privacy-policy,about-us
    'open_pages' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_OPEN_PAGES', ''))))),
];
