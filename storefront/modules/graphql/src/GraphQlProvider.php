<?php

namespace Laragento\GraphQl;

use App\Features;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laragento\GraphQl\Http\GraphQlController;

/**
 * "graphql" in STORE_ENTERPRISE: the queries of Magento's GraphQL that a storefront needs, at /graphql.
 * The Composer package genaker/laragento-graphql. What is off does nothing.
 */
class GraphQlProvider extends ServiceProvider
{
    public const FEATURE = 'graphql';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/graphql.php', 'graphql');
        config(['enterprise.features' => array_values(array_unique([...config('enterprise.features'), self::FEATURE]))]);
        $this->app->scoped(Server::class);
    }

    public function boot(): void
    {
        if (! $this->app->make(Features::class)->isOn(self::FEATURE)) {
            return;
        }
        $path = config('graphql.path');
        // a page of any website may ask, as it may ask /api
        config(['cors.paths' => array_values(array_unique([...(array) config('cors.paths'), $path]))]);
        if (! $this->app->routesAreCached()) {
            $limit = config('graphql.limit');
            Route::match(['get', 'post'], $path, GraphQlController::class)->name('graphql')
                ->middleware($limit > 0 ? ["throttle:{$limit},1,graphql"] : []);
        }
    }
}
