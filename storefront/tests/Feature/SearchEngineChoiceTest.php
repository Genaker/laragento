<?php

namespace Tests\Feature;

use App\Providers\StoreProvider;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Search;
use Laragento\Search\DatabaseEngine;
use Laragento\Search\ElasticEngine;
use Tests\TestCase;

class SearchEngineChoiceTest extends TestCase
{
    public function test_the_index_of_magento_or_the_tables(): void
    {
        // the tests read the tables
        $this->assertInstanceOf(DatabaseEngine::class, Search::make()->engine());

        $boot = new \ReflectionMethod(StoreProvider::class, 'bootSearch');
        config(['store.search' => 'auto']);
        $boot->invoke(new StoreProvider($this->app));
        DB::table('core_config_data')->where('path', 'catalog/search/engine')->delete();
        $this->assertInstanceOf(DatabaseEngine::class, Search::make()->engine(), 'Magento does not search in Elasticsearch');

        DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => 'catalog/search/engine', 'value' => 'elasticsearch8']);
        Cache::make()->newRequest();
        $this->assertInstanceOf(ElasticEngine::class, Search::make()->engine());

        config(['store.search' => 'database']);
        $boot->invoke(new StoreProvider($this->app));
        $this->assertInstanceOf(DatabaseEngine::class, Search::make()->engine());
    }
}
