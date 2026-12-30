<?php

return [
    // a folder in themes/, see App\Theme
    'theme' => env('STORE_THEME', 'laragento'),
    'root' => env('MAGENTO_ROOT'),
    'key' => env('MAGENTO_KEY'),
    // an open connection for the next request; null is the best for the database, see StoreProvider
    'persistent' => env('DB_PERSISTENT'),
    // Databases of Redis for the store alone: Magento has 0, 1 and 2 as a rule, and its "cache:flush" empties a whole database
    'redis' => ['cache' => (int) env('REDIS_CACHE_DB', 10), 'default' => (int) env('REDIS_DB', 11)],
    'media' => env('MAGENTO_MEDIA_URL'),
    // smaller pictures in AVIF and WebP, kept in public/img; see App\Pictures
    'pictures' => env('STORE_PICTURES', true),
    // compressed pages, for a web server that does not compress
    'gzip' => env('STORE_GZIP', true),
    'website' => env('MAGENTO_WEBSITE'),
    // how many are left, on the page of a product: total, warehouses or no
    'quantity' => env('STORE_QUANTITY', 'total'),
    // Multi-Source Inventory; null looks into app/etc/config.php of Magento, and without it at the tables
    'msi' => env('STORE_MSI'),
    // where the number of a parcel leads: the code of the carrier in Magento => the address
    'tracking' => [
        'ups' => 'https://www.ups.com/track?tracknum={number}',
        'usps' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels={number}',
        'fedex' => 'https://www.fedex.com/fedextrack/?trknbr={number}',
        'dhl' => 'https://www.dhl.com/en/express/tracking.html?AWB={number}',
    ],
    'payments' => array_values(array_filter(explode(',', (string) env('STORE_PAYMENTS', '')))),
    // requests to the API in a minute from one address, 0 is without a limit
    'api_limit' => (int) env('STORE_API_LIMIT', 300),
    // the description of the API at /api/docs
    'api_docs' => (bool) env('STORE_API_DOCS', true),
    // letters go through the queue and not at once, see App\Letters
    'email_queue' => (bool) env('STORE_EMAIL_QUEUE', false),
    // what finds the products of a search: "auto" is the index of Magento in Elasticsearch or OpenSearch when Magento uses one, the index of
    // Postgres Search when it uses that, and the tables otherwise; "database" is always the tables
    'search' => env('STORE_SEARCH', 'auto'),
    // "http://opensearch:9200" when the store sees the server at another address than Magento does; empty takes the one of Magento
    'search_address' => env('STORE_SEARCH_ADDRESS') ?: null,
    // types of the cache that are on, see Laragento\Modules\Cache
    'cache' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_CACHE', 'config,data,FPC'))))),
    'cache_seconds' => (int) env('STORE_CACHE_SECONDS', 3600),
    // for Cloudflare or Varnish in front of the store: how long they keep the page of a guest, and how long they may show an old one
    // while they ask for a new one. 0: the pages do not say that they can be kept there
    'edge' => ['seconds' => (int) env('STORE_EDGE_SECONDS', 0), 'stale' => (int) env('STORE_EDGE_STALE_SECONDS', 30),
        // "fastly" gets the tags as Surrogate-Key and with the names of its module for Magento, everybody else as Cache-Tag
        'for' => env('STORE_EDGE_FOR', '')],
    // who gets a page that is the same for many, with the cart and the name from /parts: "guests", or "all": the customers of a group too
    'parts' => env('STORE_PARTS', 'guests'),
    // a kept page is answered before Laravel starts, see App\EarlyPage
    'cache_early' => (bool) env('STORE_CACHE_EARLY', true),
    // the products in the widgets of CMS pages and blocks, with their prices and stock: "all" keeps one copy for everybody of a customer group, also for
    // customers with own prices (those are on the page of a product); "not-personal" reads them each time for such customers; "none" for everybody
    'cache_cms_products' => env('STORE_CACHE_CMS_PRODUCTS', 'all'),
    // the page of a product: "version" keeps what the product is while one short query says that it was not saved, and reads
    // the prices and the stock each time with one more call; "none" reads everything each time
    'cache_products' => env('STORE_CACHE_PRODUCTS', 'version'),
    // The cache inside the Redis cache of Magento, so Magento itself deletes what it has changed, see App\MagentoCache. The server, the database
    // and the prefix come from app/etc/env.php of MAGENTO_ROOT; without it from REDIS_HOST and these. "format" is symfony or zend
    'cache_shared' => [
        'on' => (bool) env('STORE_CACHE_SHARED', false), 'prefix' => env('STORE_CACHE_SHARED_PREFIX'),
        'database' => env('STORE_CACHE_SHARED_DB'), 'format' => env('STORE_CACHE_SHARED_FORMAT'),
    ],
    // the products of a category and of search, and the counts of the filters: "tables" of the database, or "search", the index of Magento in
    // Elasticsearch or OpenSearch, as Magento does it, or "json": the tables, and the options of the filters from the JSON index of PostgreSQL (the module Genaker_PgFlatIndex);
    // when the index is not there or does not answer, the tables are read all the same
    'lists' => env('STORE_LISTS', 'tables'),
    // where the attributes of products are read: "tables" of Magento, or "json", the JSON index of PostgreSQL (the module Genaker_PgFlatIndex);
    // when that is not there or not current, the tables are read all the same
    'product_data' => env('STORE_PRODUCT_DATA', 'tables'),
    // load balancers or a CDN in front of the store, whose X-Forwarded-For is believed: addresses, or * for all. Without it every visitor has the address of the proxy
    'proxies' => env('STORE_PROXIES') === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_PROXIES', ''))))),
    // computers that may clear it, as Magento does for Varnish
    'purge_from' => array_filter(array_map('trim', explode(',', (string) env('STORE_PURGE_FROM', '127.0.0.1,::1')))),
];
