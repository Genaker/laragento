<?php

use App\Enterprise\Credits;
use App\Enterprise\PriceFile;
use App\Letters;
use App\Overrides;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Laragento\Modules\Cache;
use Laragento\Modules\Emails;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Payments;
use Laravel\Pulse\PulseServiceProvider;
use Laravel\Telescope\TelescopeServiceProvider;

// as "bin/magento cache:clean": "FPC" is all pages, "FPC --tag=cat_p_12" the pages with this product, without a type it cleans all types
Artisan::command('laragento:cache:clean {types?* : config, data, FPC} {--tag=* : cat_p_12 is a product, cat_c_4 a category, cms_p_2 a page}', function (array $types) {
    $tags = $this->option('tag');
    foreach ($types as $type) {
        Cache::make()->clearType($type, $tags ?: null);
    }
    if (! $types) {
        $tags ? Cache::make()->clearTags($tags) : Cache::make()->clear();
    }
    $this->info('Cleaned: '.(implode(', ', $types) ?: 'everything').($tags ? ' with '.implode(', ', $tags) : ''));
})->purpose('Clean the cache of the store by types or by the tags of Magento');

Artisan::command('laragento:cache:status', function () {
    $this->table(['type', 'is on'], array_map(fn ($type) => [$type, Cache::make()->isOn($type) ? 'yes' : 'no'], Cache::TYPES));
})->purpose('Which types of the cache are on, see STORE_CACHE in .env');

// a class of your own instead of the one of the store
Artisan::command('laragento:override {class? : Prices, ProductController or a full name; without it the list}', function (?string $class = null) {
    $overrides = app(Overrides::class);
    if ($class === null) {
        $this->table(['class of the store', 'your class'], collect($overrides->all())->map(fn ($own, $original) => [$original, $own])->values());

        return 0;
    }
    if (! $original = $overrides->find($class)) {
        $this->error("There is no class {$class}");

        return 1;
    }
    $file = base_path(Overrides::FOLDER.'/'.str_replace('\\', '/', $original).'.php');
    if (is_file($file)) {
        $this->error("{$file} is there already");

        return 1;
    }
    [$namespace, $name] = [Str::beforeLast($original, '\\'), class_basename($original)];
    File::ensureDirectoryExists(dirname($file));
    File::put($file, "<?php\n\nnamespace Overrides\\{$namespace};\n\nuse {$original} as Original;\n\nclass {$name} extends Original\n{\n    // only the functions that are different\n}\n");
    $this->info("{$file} is used from now on");

    return 0;
})->purpose('Make a class of your own that extends one of the store, or list them');

// for documents that your own code makes; Magento sends the e-mails for the ones from its admin panel
Artisan::command('laragento:emails:send {type : order, invoice, shipment or creditmemo} {number}', function (string $type, string $number) {
    $send = ['order' => 'sendOrder', 'invoice' => 'sendInvoice', 'shipment' => 'sendShipment', 'creditmemo' => 'sendCreditmemo'][$type] ?? null;
    if (! $send) {
        $this->error('The type is order, invoice, shipment or creditmemo');

        return 1;
    }
    $isSent = Emails::make()->$send($number);
    $isSent ? $this->info('Sent') : $this->warn('Not sent: there is no such number, it was sent before, or these e-mails are off in Magento');

    return $isSent ? 0 : 1;
})->purpose('Send the e-mail about an order, an invoice, a shipment or a refund, once');

Artisan::command('laragento:payments:expire', function () {
    foreach (Payments::make()->expire() as $number => $state) {
        $this->line("{$number}: {$state}");
    }
})->purpose('Cancel the orders that nobody has paid for in time, see PAYMENTS_MINUTES in .env');
Schedule::command('laragento:payments:expire')->everyTenMinutes()->withoutOverlapping();

if (in_array('customer-prices', config('enterprise.on'), true)) {
    Artisan::command('laragento:prices:import {file : CSV with the columns name, sku, qty, price}', function (PriceFile $prices, string $file) {
        try {
            $done = $prices->import($file, author: 'import');
        } catch (ModuleException $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->info("Prices saved: {$done['saved']}, removed: {$done['removed']}");
    })->purpose('Prices for customers and companies from a file, see App\\Enterprise\\PriceFile');
}

if (config('enterprise.on')) {
    Artisan::command('laragento:balances:settle', function () {
        foreach (app(Credits::class)->settle() as $what => $count) {
            $this->line("{$what}: {$count}");
        }
    })->purpose('Gift cards, credit and points after what was done in Magento: canceled, refunded, complete');
    Schedule::command('laragento:balances:settle')->everyFiveMinutes()->withoutOverlapping();
}

// a payment without a provider, such as a bank account: your own process can call these, or Payments::confirm() and decline() in PHP
Artisan::command('laragento:payments:waiting {method=bankaccount}', function (string $method) {
    foreach (Payments::make()->waiting($method) as $number) {
        $this->line($number);
    }
})->purpose('Numbers of the orders that wait for the money');

Artisan::command('laragento:payments:confirm {number} {transaction : from the bank} {--amount= : what has come, when it can be another sum}', function (string $number, string $transaction) {
    $amount = $this->option('amount');
    $this->line(Payments::make()->confirm($number, $transaction, $amount === null ? null : (float) $amount));
})->purpose('The money for an order has come');

Artisan::command('laragento:payments:decline {number} {why=The payment was declined}', function (string $number, string $why) {
    $this->line(Payments::make()->decline($number, $why));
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
if (config('store.email_queue') && app(Letters::class)->connection() === 'database') {
    // the scheduler does the work of the queue and stops
    Schedule::command('queue:work database --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(5);
}
