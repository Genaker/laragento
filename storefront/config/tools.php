<?php

return [
    // panels that are on: pulse, telescope
    'on' => array_values(array_intersect(['pulse', 'telescope'], array_map(fn ($name) => strtolower(trim($name)), explode(',', (string) env('STORE_TOOLS', ''))))),
    // the browser asks for them; without a password nobody comes in
    'user' => (string) env('STORE_TOOLS_USER', 'admin'),
    'password' => (string) env('STORE_TOOLS_PASSWORD', ''),
    // their tables, and the queue, are in a file of SQLite and not in the database of Magento
    'database' => env('STORE_TOOLS_DATABASE') ?: storage_path('app/tools.sqlite'),
    // milliseconds; a page of the store takes tens of them, a second is too late to call it slow
    'slow_request' => (int) env('PULSE_SLOW_REQUESTS_THRESHOLD', 500),
    'slow_query' => (int) env('PULSE_SLOW_QUERIES_THRESHOLD', 100),
    // the queries of a category have hundreds of product IDs
    'query_length' => (int) env('PULSE_SLOW_QUERIES_MAX_QUERY_LENGTH', 1000),
    // records are deleted after so many hours
    'telescope_hours' => (int) env('STORE_TELESCOPE_HOURS', 24),
];
