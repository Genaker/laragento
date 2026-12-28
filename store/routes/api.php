<?php

use Laragento\Api;

// the same store for a mobile application, with the tokens of Magento
Route::middleware('throttle:300,1')->group(fn () => Api::routes(config('store.payments')));
