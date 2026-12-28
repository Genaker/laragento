<?php

use Illuminate\Support\Facades\Artisan;
use Laragento\Modules\Cache;

// as "bin/magento cache:clean": "FPC" is all pages, "FPC --tag=cat_p_12" the pages with this product, without a type it cleans all types
Artisan::command('laragento:cache:clean {types?* : config, data, FPC} {--tag=* : cat_p_12 is a product, cat_c_4 a category, cms_p_2 a page}', function (array $types) {
    $tags = $this->option('tag');
    foreach ($types as $type) {
        Cache::clearType($type, $tags ?: null);
    }
    if (! $types) {
        $tags ? Cache::clearTags($tags) : Cache::clear();
    }
    $this->info('Cleaned: '.(implode(', ', $types) ?: 'everything').($tags ? ' with '.implode(', ', $tags) : ''));
})->purpose('Clean the cache of the store by types or by the tags of Magento');

Artisan::command('laragento:cache:status', function () {
    $this->table(['type', 'is on'], array_map(fn ($type) => [$type, Cache::isOn($type) ? 'yes' : 'no'], Cache::TYPES));
})->purpose('Which types of the cache are on, see STORE_CACHE in .env');
