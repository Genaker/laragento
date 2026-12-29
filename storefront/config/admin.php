<?php

use App\Admin\CustomerGrid;
use App\Admin\InvoiceGrid;
use App\Admin\OrderGrid;
use App\Admin\ProductGrid;

return [
    // the address of the panel, such as "manage"; empty is without a panel. It must not be the one of Magento when both are on one domain
    'path' => trim((string) env('STORE_ADMIN', ''), '/'),
    // the pages in their order: the name in the address => the class; yours extends App\Admin\Grid
    'grids' => [
        'orders' => OrderGrid::class,
        'invoices' => InvoiceGrid::class,
        'customers' => CustomerGrid::class,
        'products' => ProductGrid::class,
    ],
];
