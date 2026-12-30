<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Search\ElasticServer;
use Tests\TestCase;

/** "php artisan laragento:search:reindex" fills the index of Magento in Elasticsearch or OpenSearch */
class SearchReindexCommandTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_command_fills_the_index_of_each_store_view(): void
    {
        $server = new class extends ElasticServer
        {
            public array $sent = [];

            public function send(string $method, string $path, array|string|null $body = null, ?float $seconds = null): ?array
            {
                $this->sent[] = "{$method} {$path}";

                return str_starts_with($path, '_alias/') ? [] : ['acknowledged' => true];
            }
        };
        $this->app->instance(ElasticServer::class, $server);
        DB::table('core_config_data')->where('path', 'like', 'catalog/search/%')->delete();
        Cache::make()->newRequest();
        $this->artisan('laragento:search:reindex')->expectsOutputToContain('Magento does not search in Elasticsearch or OpenSearch')->assertExitCode(1);
        $this->assertSame([], $server->sent);

        DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => 'catalog/search/engine', 'value' => 'elasticsearch8']);
        Cache::make()->newRequest();
        $this->artisan('laragento:search:reindex', ['--store' => ['default']])->expectsOutputToContain('Store view default: ')->assertExitCode(0);
        $this->assertSame(['GET _alias/magento2_product_1', 'PUT magento2_product_1_v1', 'POST _bulk'], array_slice($server->sent, 0, 3));
        $this->assertSame(['POST magento2_product_1_v1/_refresh', 'POST _aliases'], array_slice($server->sent, -2));

        $server->sent = [];
        $this->artisan('laragento:search:reindex')->expectsOutputToContain('Store view 1: ')->assertExitCode(0);
        $stores = DB::table('store')->where('store_id', '>', 0)->where('is_active', 1)->count();
        $this->assertCount($stores, array_filter($server->sent, fn ($one) => $one === 'POST _aliases'));
    }
}
