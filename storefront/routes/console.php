<?php

use App\Letters;
use App\Overrides;
use App\Translations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Laragento\Modules\Cache;
use Laragento\Modules\Emails;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Payments;
use Laragento\Search\ElasticIndexer;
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

// the words of the store from the translations that the shop on Magento has: laragento:translations:import de_DE /var/www/magento
Artisan::command('laragento:translations:import {locale : of Magento, such as uk_UA or de_DE} {from?* : folders with i18n/<locale>.csv (the root of Magento, a language pack) or .csv files; without it MAGENTO_ROOT}
    {--to= : the file to write, by default lang/<the first two letters>.json} {--force : also change the texts that are translated already}
    {--no-database : without the inline translations of the admin panel} {--missing : list the texts that Magento has no translation for}', function (Translations $translations) {
    $locale = $this->argument('locale');
    $from = $this->argument('from') ?: array_filter([config('store.root')]);
    foreach ($from as $path) {
        if (! file_exists($path)) {
            return $this->fail("There is no {$path}");
        }
    }
    $texts = $translations->texts();
    $found = $translations->translate($texts, $translations->ofMagento($locale, $from, ! $this->option('no-database')));
    $file = $this->option('to') ?: lang_path(substr($locale, 0, 2).'.json');
    $changed = $translations->write($file, $found, $this->option('force'));
    $have = json_decode(file_get_contents($file), true);
    $missing = array_values(array_filter($texts, fn ($text) => ! isset($have[$text])));
    $this->info(count($found).' of '.count($texts)." texts of the store are translated in Magento, {$changed} are written to {$file}");
    $this->line(count($missing).' are left without a translation'.($this->option('missing') ? ':' : '; --missing lists them'));
    if ($this->option('missing')) {
        array_map(fn ($text) => $this->line($text), $missing);
    }
})->purpose('Translate the store with the translations of Magento: language packs, modules, themes and the admin panel');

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

// what "bin/magento indexer:reindex catalogsearch_fulltext" does, when Magento has not done it
Artisan::command('laragento:search:reindex {--store=* : IDs or codes of store views; without it all of them}', function () {
    try {
        $stores = $this->option('store');
        $done = $stores ? array_combine($stores, array_map(fn ($store) => ElasticIndexer::make()->reindex(ctype_digit($store) ? (int) $store : $store), $stores))
            : ElasticIndexer::make()->reindexAll();
    } catch (ModuleException $failure) {
        $this->error($failure->getMessage());

        return 1;
    }
    foreach ($done as $store => $count) {
        $this->line("Store view {$store}: {$count} products");
    }
})->purpose('Fill the search index of Magento in Elasticsearch or OpenSearch again, without Magento');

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
