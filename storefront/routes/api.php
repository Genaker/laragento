<?php

use Laragento\Api;
use Laragento\JsonApi\JsonApi;

// the same store for a mobile application, with the tokens of Magento
$limit = config('store.api_limit');
// an own counter for every limit: without a name all of them count together for one address
// JsonApi is first: then "too many requests" is in the form of JSON:API too
Route::middleware([JsonApi::class, ...$limit > 0 ? ["throttle:{$limit},1,api"] : []])->group(function () {
    Api::routes(config('store.payments'));
    // /api/docs is Swagger UI, /api/openapi.json is for programs
    config('store.api_docs') && Api::docs();
});
