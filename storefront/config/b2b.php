<?php

use App\B2B\BasketFile;
use App\B2B\CatalogFile;
use App\B2B\CompanyFile;
use App\B2B\PriceFile;

// the module app/B2B; what of it is on is in config/enterprise.php
return [
    // the lists that can be imported and exported as CSV
    'files' => [
        'companies' => CompanyFile::class,
        'baskets' => BasketFile::class,
        'customer-prices' => PriceFile::class,
        'customer-catalog' => CatalogFile::class,
    ],
    // for "login-only": what a visitor sees too, such as privacy-policy,about-us
    'open_pages' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_OPEN_PAGES', ''))))),
];
