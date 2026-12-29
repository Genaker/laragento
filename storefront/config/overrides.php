<?php

/**
 * Your classes instead of the ones of the store: "this class is replaced with that one". Your class can be in any folder that Composer knows.
 *
 * - A controller, Shop, Widgets, a class of App\Pages: extend the original and write only what is different.
 * - A class where all functions are static, as the ones of Laragento\Modules: extend it by its name with "Original" at the end,
 *   class Prices extends \Laragento\Modules\PricesOriginal
 * - A path of a file is possible too, then the class in it has the name of the original.
 */
return [
    // App\Http\Controllers\ProductController::class => App\Custom\ProductController::class,
    // Laragento\Modules\Prices::class => App\Custom\Prices::class,
    // Laragento\Modules\Delivery::class => 'modules/delivery/Delivery.php',
];
