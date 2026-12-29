<?php

namespace App\Providers;

use App\Http\Middleware\ToolsLogin;
use App\QueryWatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Pulse\PulseServiceProvider;
use Laravel\Pulse\Recorders;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\IncomingExceptionEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeServiceProvider;
use Laravel\Telescope\Watchers;
use Livewire\LivewireServiceProvider;

/**
 * Laravel Pulse and Telescope: STORE_TOOLS=pulse,telescope in .env and "php artisan laragento:tools:install". What is not in the setting is not
 * even loaded. Their tables are in a file of SQLite, the database of Magento stays as it is.
 */
class ToolsProvider extends ServiceProvider
{
    /** Never written, wherever the store runs */
    private const SECRET = ['_token', 'password', 'password_confirmation', 'current_password', 'new_password', 'details', 'token'];

    public function register(): void
    {
        config([
            'database.connections.tools' => [
                'driver' => 'sqlite', 'database' => config('tools.database'), 'prefix' => '', 'foreign_key_constraints' => true,
                // several visitors write at the same time
                'journal_mode' => 'wal', 'synchronous' => 'normal', 'busy_timeout' => 5000,
            ],
            // QUEUE_CONNECTION=database
            'queue.connections.database.connection' => 'tools',
            'queue.failed.database' => 'tools',
        ]);
        // before "laragento:tools:install" there is no place to write to
        if (! is_file(config('tools.database'))) {
            return;
        }
        $this->isOn('pulse') && $this->registerPulse();
        $this->isOn('telescope') && $this->registerTelescope();
    }

    public function boot(): void
    {
        $this->isOn('pulse') && $this->app->booted(fn () => Gate::define('viewPulse', fn ($user = null) => ToolsLogin::isAllowed(request())));
    }

    private function isOn(string $tool): bool
    {
        return in_array($tool, config('tools.on'), true);
    }

    private function registerPulse(): void
    {
        $this->app->register(LivewireServiceProvider::class);
        $this->app->register(PulseServiceProvider::class);
        config([
            'pulse.enabled' => true,
            'pulse.storage.database.connection' => 'tools',
            'pulse.middleware' => [ToolsLogin::class, 'web', \Laravel\Pulse\Http\Middleware\Authorize::class],
            // the customers of Magento are not users of Laravel
            'pulse.recorders.'.Recorders\UserRequests::class.'.enabled' => false,
            'pulse.recorders.'.Recorders\UserJobs::class.'.enabled' => false,
            // a page of the store takes tens of milliseconds, a second is too late to call it slow
            'pulse.recorders.'.Recorders\SlowRequests::class.'.threshold' => env('PULSE_SLOW_REQUESTS_THRESHOLD', 500),
            'pulse.recorders.'.Recorders\SlowQueries::class.'.threshold' => env('PULSE_SLOW_QUERIES_THRESHOLD', 100),
            // the queries of a category have hundreds of product IDs
            'pulse.recorders.'.Recorders\SlowQueries::class.'.max_query_length' => env('PULSE_SLOW_QUERIES_MAX_QUERY_LENGTH', 1000),
            // these keys have the addresses of the visitors
            'pulse.recorders.'.Recorders\CacheInteractions::class.'.ignore' => [
                ...config('pulse.recorders.'.Recorders\CacheInteractions::class.'.ignore'), '/^tools-login/', '/^livewire-/', '/^[a-f0-9]{40}(:timer)?$/',
            ],
        ]);
    }

    private function registerTelescope(): void
    {
        $this->app->register(TelescopeServiceProvider::class);
        $isLocal = $this->app->environment('local');
        config([
            'telescope.enabled' => true,
            'telescope.storage.database.connection' => 'tools',
            'telescope.middleware' => [ToolsLogin::class, 'web', \Laravel\Telescope\Http\Middleware\Authorize::class],
            'telescope.watchers.'.QueryWatcher::class => config('telescope.watchers.'.Watchers\QueryWatcher::class),
            'telescope.watchers.'.Watchers\QueryWatcher::class => false,
            // whole pages are kept there
            'telescope.watchers.'.Watchers\CacheWatcher::class.'.enabled' => false,
        ]);
        if (! $isLocal) {
            // these keep letters, forms and values of the customers
            foreach ([Watchers\MailWatcher::class, Watchers\LogWatcher::class, Watchers\EventWatcher::class, Watchers\ViewWatcher::class, Watchers\ModelWatcher::class,
                Watchers\RedisWatcher::class, Watchers\ClientRequestWatcher::class, Watchers\NotificationWatcher::class, Watchers\DumpWatcher::class, Watchers\GateWatcher::class] as $watcher) {
                config(["telescope.watchers.{$watcher}" => false]);
            }
            Telescope::filter(self::withoutCustomers(...));
        }
        Telescope::hideRequestHeaders(['cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'php-auth-user']);
        Telescope::hideRequestParameters(self::SECRET);
        Telescope::hideResponseParameters(self::SECRET);
        Telescope::auth(ToolsLogin::isAllowed(...));
    }

    /** In a working store the record says what was asked and how long it took, but not by whom and with which data */
    public static function withoutCustomers(IncomingEntry $entry): bool
    {
        foreach (['payload', 'session', 'response', 'headers', 'response_headers', 'context'] as $part) {
            if (isset($entry->content[$part])) {
                $entry->content[$part] = [];
            }
        }
        if (isset($entry->content['uri'])) {
            // the search words, and the links with a signature
            $entry->content['uri'] = preg_replace('~/customer/reset/.*~', '/customer/reset/...', strtok($entry->content['uri'], '?'));
        }
        unset($entry->content['ip_address']);
        if ($entry instanceof IncomingExceptionEntry && $entry->exception instanceof QueryException) {
            // its message has the values, and the one of the database can have them too
            $entry->content['message'] = "SQLSTATE[{$entry->exception->getCode()}] ".$entry->exception->getSql();
        }

        return true;
    }
}
