<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Search;
use Laragento\Search\DatabaseEngine;
use Laragento\Modules\ModuleException;
use Laragento\Search\ElasticEngine;
use Laragento\Search\ElasticIndexer;
use Laragento\Search\ElasticServer;
use Laragento\Search\Engine;
use Laragento\Search\PostgresEngine;
use Laragento\Search\SearchQuery;
use Tests\TestCase;

/** Where the found products come from: another search engine, the index of Postgres Search or the simple search */
class SearchEngineTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Search::make()->using(null);
        parent::tearDown();
    }

    public function test_the_index_of_magento_is_filled_without_magento(): void
    {
        $server = new class extends ElasticServer
        {
            public array $sent = [];

            public array $answers = [];

            public function send(string $method, string $path, array|string|null $body = null, ?float $seconds = null): ?array
            {
                $this->sent[] = [$method, $path, $body];

                return array_key_exists("{$method} {$path}", $this->answers) ? $this->answers["{$method} {$path}"] : ['acknowledged' => true];
            }
        };
        $this->app->instance(ElasticServer::class, $server);
        DB::table('core_config_data')->where('path', 'like', 'catalog/search/%')->delete();
        Cache::make()->newRequest();
        try {
            ElasticIndexer::make()->reindex(1);
            $this->fail('Magento searches in another place');
        } catch (ModuleException $failure) {
            $this->assertSame([], $server->sent);
        }
        foreach (['engine' => 'opensearch', 'opensearch_index_prefix' => 'shop'] as $path => $value) {
            DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => "catalog/search/{$path}", 'value' => $value]);
        }
        Cache::make()->newRequest();

        // Magento has made the index before: its settings and fields are kept, the new index takes its place and the old one goes away
        $made = ['settings' => ['index' => ['analysis' => ['analyzer' => ['default' => ['type' => 'custom']]], 'uuid' => 'old', 'mapping' => ['total_fields' => ['limit' => '1202']]]],
            'mappings' => ['properties' => ['sku' => ['type' => 'text']]], 'aliases' => ['shop_product_1' => []]];
        $server->answers = ['GET _alias/shop_product_1' => ['shop_product_1_v4' => ['aliases' => ['shop_product_1' => []]]], 'GET shop_product_1_v4' => ['shop_product_1_v4' => $made]];
        $count = ElasticIndexer::make()->reindex(1);
        $this->assertGreaterThan(0, $count);
        $sent = array_column($server->sent, 2, 1);
        $this->assertSame(['settings' => ['index' => ['analysis' => $made['settings']['index']['analysis'], 'mapping' => $made['settings']['index']['mapping']]],
            'mappings' => $made['mappings']], $sent['shop_product_1_v5']);
        $this->assertSame(['actions' => [['remove' => ['index' => 'shop_product_1_v4', 'alias' => 'shop_product_1']], ['add' => ['index' => 'shop_product_1_v5', 'alias' => 'shop_product_1']]]], $sent['_aliases']);
        $this->assertSame(['DELETE', 'shop_product_1_v4', null], end($server->sent));

        // what Magento writes about a product
        $lines = array_map(fn ($line) => json_decode($line, true), explode("\n", trim(implode('', array_column(array_filter($server->sent, fn ($one) => $one[1] === '_bulk'), 2)))));
        $this->assertCount($count * 2, $lines);
        $this->assertSame(['index' => ['_index' => 'shop_product_1_v5', '_id' => '1']], $lines[0]);
        $bag = $lines[1];
        $this->assertSame(['1', '24-MB01', 'joust duffle bag', 1, 'Enabled', 4], [$bag['store_id'], $bag['sku'], $bag['name'], $bag['status'], $bag['status_value'], $bag['visibility']]);
        $this->assertStringNotContainsString('<', $bag['description']);
        $this->assertContains(4, $bag['category_ids']);
        $this->assertSame(['0', 'Bags', '34.000000'], [$bag['position_category_4'], $bag['name_category_4'], $bag['price_0_1']]);
        // a configurable product is found by what its products have
        $hoodie = array_values(array_filter($lines, fn ($line) => ($line['sku'] ?? null) === 'MH01'))[0];
        $this->assertSame('MH01', $hoodie['sku']);
        $this->assertStringContainsString("chaz kangeroo hoodie\nchaz kangeroo hoodie-xs-black", $hoodie['name']);
        $this->assertContains('Black', $hoodie['color_value']);
        $this->assertCount(count($hoodie['color']), $hoodie['color_value']);

        // no index yet: the first one, with the fields of Magento
        $server->sent = [];
        $server->answers = ['GET _alias/shop_product_1' => ['error' => ['reason' => 'alias [shop_product_1] missing'], 'status' => 404]];
        $this->assertSame($count, ElasticIndexer::make()->reindex(1));
        $first = array_column($server->sent, 2, 1)['shop_product_1_v1'];
        $this->assertSame(['type' => 'stemmer', 'language' => 'english'], $first['settings']['index']['analysis']['filter']['default_stemmer']);
        $this->assertSame(['type' => 'text', 'copy_to' => ['_search']], $first['mappings']['properties']['description']);
        $this->assertSame(['type' => 'integer'], $first['mappings']['properties']['color']);
        $this->assertSame([['add' => ['index' => 'shop_product_1_v1', 'alias' => 'shop_product_1']]], array_column($server->sent, 2, 1)['_aliases']['actions']);

        // a product is refused: the half-filled index is removed, the old one still answers
        $server->sent = [];
        $server->answers += ['POST _bulk' => ['errors' => true, 'items' => [['index' => ['_id' => '1', 'error' => ['reason' => 'no room']]]]]];
        try {
            ElasticIndexer::make()->reindex(1);
            $this->fail('The server has refused a product');
        } catch (ModuleException $failure) {
            $this->assertStringContainsString('no room', $failure->getMessage());
        }
        $this->assertSame(['DELETE', 'shop_product_1_v1', null], end($server->sent));
        $this->assertNotContains('_aliases', array_column($server->sent, 1));

        // the server is down
        $server->answers = ['GET _alias/shop_product_1' => null];
        $this->expectException(ModuleException::class);
        ElasticIndexer::make()->reindex(1);
    }

    public function test_your_own_engine(): void
    {
        Search::make()->using($own = $this->ownEngine());

        $found = Search::make()->products('anything');

        $this->assertSame([['anything', 1]], $own->asked);
        $this->assertSame([3, 1], array_column($found['items'], 'id'), 'the order of the engine, without what is not in the shop');
        $this->assertSame(2, $found['total']);
        $this->assertNotEmpty($found['filters']);
        $this->assertSame($own, Search::make()->engine());
    }

    public function test_an_engine_that_is_not_ready_leaves_it_to_the_next_one(): void
    {
        $simple = Search::make()->ids('hoodie');
        $this->assertNotEmpty($simple);
        $this->assertInstanceOf(DatabaseEngine::class, Search::make()->engine());

        Search::make()->using($own = $this->ownEngine());
        $own->isReady = false;

        $this->assertSame($simple, Search::make()->ids('hoodie'));
        $this->assertSame([], $own->asked);
    }

    public function test_the_index_of_magento_in_elasticsearch_or_opensearch(): void
    {
        $engine = new class extends ElasticEngine
        {
            public array $asked = [];

            public ?array $answer = ['hits' => ['hits' => []]];

            protected function ask(string $path, array $question): ?array
            {
                $this->asked[] = [$path, $question['query']['bool']['must']['multi_match']['query'], $question['query']['bool']['must']['multi_match']['operator']];

                return $this->answer;
            }
        };
        DB::table('core_config_data')->where('path', 'like', 'catalog/search/%')->delete();
        Cache::make()->newRequest();
        $this->assertFalse($engine->isReady(1), 'Magento searches in its own way');
        Search::make()->using($engine);
        $this->assertInstanceOf(DatabaseEngine::class, Search::make()->engine());

        foreach (['engine' => 'opensearch', 'opensearch_server_hostname' => 'search.test', 'opensearch_server_port' => '9201', 'opensearch_index_prefix' => 'shop',
            'opensearch_enable_auth' => '1', 'opensearch_username' => 'me', 'opensearch_password' => 'word'] as $path => $value) {
            DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => "catalog/search/{$path}", 'value' => $value]);
        }
        Cache::make()->newRequest();
        $this->assertSame($engine, Search::make()->engine());

        // nothing has all the words: any of them
        $this->assertSame([], Search::make()->ids('black hoodie'));
        $this->assertSame([['shop_product_1/_search', 'black hoodie', 'and'], ['shop_product_1/_search', 'black hoodie', 'or']], $engine->asked);

        // the order of the index, and the rest from the tables
        $engine->answer = ['hits' => ['hits' => [['_id' => '3'], ['_id' => '999999'], ['_id' => '1']]]];
        $found = Search::make()->products('bag');
        $this->assertSame([3, 1], array_column($found['items'], 'id'));
        $this->assertNotEmpty($found['filters']);

        // the server is down: the simple search answers
        $engine->answer = null;
        $this->assertSame((new DatabaseEngine)->ids('hoodie', 1), Search::make()->ids('hoodie'));
        $this->assertNotEmpty(Search::make()->ids('hoodie'));
        $this->assertSame([], Search::make()->ids('h'));
    }

    public function test_an_engine_can_do_everything_itself(): void
    {
        Search::make()->using(new class extends Engine
        {
            public function isReady(int $storeId): bool
            {
                return $storeId === 1;
            }

            public function ids(string $text, int $storeId): array
            {
                return [];
            }

            public function products(SearchQuery $query): array
            {
                return ['query' => $query];
            }
        });

        $query = Search::make()->products('bag', ['color' => [49]], '-price', 2, 5, 3)['query'];

        $this->assertEquals(new SearchQuery('bag', 1, ['color' => [49]], '-price', 2, 5, 3), $query);
    }

    public function test_the_index_of_postgres_search(): void
    {
        $engine = new PostgresEngine;
        $this->assertFalse($engine->isReady(1), 'this shop has another search engine');
        if (DB::getDriverName() !== 'pgsql') {
            $this->useEngine('postgres');
            $this->assertFalse($engine->isReady(1), 'MySQL has no such index');

            return;
        }
        $this->makeIndex([
            1 => ["'joust':1A 'duffl':2B 'bag':3B", false], 2 => ["'joust':1C 'bag':2C", false],
            3 => ["'bag':1A 'creme':2B", false], 4 => ["'joust':1A", true],
        ]);
        $this->assertFalse($engine->isReady(1), 'the index is there but the shop does not use it');
        $this->useEngine('postgres');

        $this->assertInstanceOf(PostgresEngine::class, Search::make()->engine());
        $this->assertSame([1, 2], $engine->ids('Joust', 1), 'a better place in the text is first, a hidden product is not found');
        $this->assertSame([1], $engine->ids('joust, DUFFLE!', 1), 'all the words');
        $this->assertSame([3], $engine->ids('crème', 1));
        $this->assertEqualsCanonicalizing([1, 2, 3], $engine->ids('bags unknownword', 1), 'no product has both, so any of them');
        $this->assertSame([], $engine->ids("' | ! & (", 1));
        $this->assertSame([], $engine->ids('the', 1), 'only a word that the index leaves out');
        $this->assertFalse($engine->isReady(2), 'there is no index of this store view');
        $this->assertSame([1, 2], array_column(Search::make()->products('joust')['items'], 'id'));
    }

    private function ownEngine(): Engine
    {
        return new class extends Engine
        {
            public array $asked = [];

            public bool $isReady = true;

            public function isReady(int $storeId): bool
            {
                return $this->isReady;
            }

            public function ids(string $text, int $storeId): array
            {
                $this->asked[] = [$text, $storeId];

                return [3, 1, 999999];
            }
        };
    }

    private function useEngine(string $name): void
    {
        DB::table('core_config_data')->updateOrInsert(
            ['scope' => 'default', 'scope_id' => 0, 'path' => 'catalog/search/engine'], ['value' => $name]
        );
    }

    private function makeIndex(array $products): void
    {
        DB::statement("CREATE TABLE IF NOT EXISTS pgsearch_index (name text PRIMARY KEY, alias text, mapping jsonb NOT NULL DEFAULT '{}',
            meta jsonb NOT NULL DEFAULT '{}', created_at timestamptz NOT NULL DEFAULT now())");
        DB::table('pgsearch_index')->insert([
            'name' => 'Magento2_product_1_v7', 'alias' => 'magento2_product_1',
            'meta' => json_encode(['cfg' => 'english', 'hidden' => true, 'weights' => ['A' => 1, 'B' => 0.8, 'C' => 0.1]]),
        ]);
        DB::statement('CREATE TABLE pgsearch_magento2_product_1_v7_x (id bigint PRIMARY KEY, fts tsvector NOT NULL, hidden boolean NOT NULL)');
        foreach ($products as $id => [$fts, $isHidden]) {
            DB::insert('INSERT INTO pgsearch_magento2_product_1_v7_x VALUES (?, ?::tsvector, ?)', [$id, $fts, $isHidden]);
        }
    }
}
