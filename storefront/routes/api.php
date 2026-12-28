<?php

use Laragento\Api;

// the same store for a mobile application, with the tokens of Magento
$limit = config('store.api_limit');
Route::middleware($limit > 0 ? "throttle:{$limit},1" : [])->group(fn () => Api::routes(config('store.payments')));
