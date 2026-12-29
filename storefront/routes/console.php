<?php

use App\Letters;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laragento\Modules\Cache;
use Laragento\Modules\Payments;
use Laravel\Pulse\PulseServiceProvider;
use Laravel\Telescope\TelescopeServiceProvider;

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

// Pulse, Telescope and the queue have their own file of SQLite: "php artisan migrate" would write to the database of Magento
Artisan::command('laragento:tools:install', function () {
    $file = config('tools.database');
    is_file($file) || touch($file);
    config(['pulse.storage.database.connection' => 'tools', 'telescope.storage.database.connection' => 'tools']);

    return $this->call('migrate', ['--database' => 'tools', '--force' => true, '--realpath' => true, '--path' => [
        base_path('vendor/laravel/pulse/database/migrations'), base_path('vendor/laravel/telescope/database/migrations'), database_path('tools'),
    ]]);
})->purpose('Make the tables of Pulse, Telescope and the queue, see STORE_TOOLS in .env');

if (app()->providerIsLoaded(PulseServiceProvider::class)) {
    // the processor, the memory and the disk, without a program that always runs
    Schedule::command('pulse:check --once')->everyMinute()->withoutOverlapping();
}
if (app()->providerIsLoaded(TelescopeServiceProvider::class)) {
    Schedule::command('telescope:prune', ['--hours' => config('tools.telescope_hours')])->hourly();
}
if (config('store.email_queue') && Letters::connection() === 'database') {
    // the scheduler does the work of the queue and stops
    Schedule::command('queue:work database --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(5);
}
