<?php

namespace Tests\Feature;

use Tests\TestCase;

class ConfigCacheTest extends TestCase
{
    /** "php artisan config:cache" keeps what the modules have added, and then they add it again on every request */
    public function test_a_module_adds_to_the_config_once(): void
    {
        $before = config()->all();
        foreach (array_keys(app()->getLoadedProviders()) as $class) {
            if (str_starts_with($class, 'Laragento\\')) {
                (new $class(app()))->register();
            }
        }
        foreach (['enterprise.features', 'store.module_namespaces', 'store.cached_routes', 'payments.on'] as $key) {
            $this->assertSame(data_get($before, $key), config($key), $key);
        }
    }
}
