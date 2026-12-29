<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laragento\Modules\Cache;
use Laragento\Modules\Payments;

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

Artisan::command('laragento:payments:expire', function () {
    foreach (Payments::expire() as $number => $state) {
        $this->line("{$number}: {$state}");
    }
})->purpose('Cancel the orders that nobody has paid for in time, see PAYMENTS_MINUTES in .env');
Schedule::command('laragento:payments:expire')->everyTenMinutes()->withoutOverlapping();

// a payment without a provider, such as a bank account: your own process can call these, or Payments::confirm() and decline() in PHP
Artisan::command('laragento:payments:waiting {method=bankaccount}', function (string $method) {
    foreach (Payments::waiting($method) as $number) {
        $this->line($number);
    }
})->purpose('Numbers of the orders that wait for the money');

Artisan::command('laragento:payments:confirm {number} {transaction : from the bank} {--amount= : what has come, when it can be another sum}', function (string $number, string $transaction) {
    $amount = $this->option('amount');
    $this->line(Payments::confirm($number, $transaction, $amount === null ? null : (float) $amount));
})->purpose('The money for an order has come');

Artisan::command('laragento:payments:decline {number} {why=The payment was declined}', function (string $number, string $why) {
    $this->line(Payments::decline($number, $why));
})->purpose('The bank has not given the money: the order is canceled');
