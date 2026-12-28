<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\PostgresIndex;
use Laragento\Modules\Search;
use Tests\TestCase;

/** Where the found products come from: another search engine, the index of Postgres Search or the simple search */
class SearchEngineTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Search::using(null);
        parent::tearDown();
    }

    public function test_another_search_engine(): void
    {
        $asked = [];
        Search::using(function (string $text, int $store) use (&$asked) {
            $asked[] = [$text, $store];

            return ['3', 1, 3, 999999];
        });

        $found = Search::products('anything');

        $this->assertSame([['anything', 1]], $asked);
        $this->assertSame([3, 1], array_column($found['items'], 'id'), 'the order of the engine, without what is not in the shop');
        $this->assertSame(2, $found['total']);
        $this->assertNotEmpty($found['filters']);
    }

    public function test_an_engine_that_cannot_answer_leaves_it_to_the_simple_search(): void
    {
        $simple = Search::ids('hoodie');
        Search::using(fn () => null);

        $this->assertNotEmpty($simple);
        $this->assertSame($simple, Search::ids('hoodie'));

        Search::using(fn () => []);
        $this->assertSame([], Search::ids('hoodie'), 'nothing found is an answer');
    }

    public function test_the_index_of_postgres_search(): void
    {
        $this->assertNull(PostgresIndex::ids('joust', 1), 'this shop has another search engine');
        if (DB::getDriverName() !== 'pgsql') {
            $this->useEngine('postgres');
            $this->assertNull(PostgresIndex::ids('joust', 1), 'MySQL has no such index');

            return;
        }
        $this->makeIndex([
            1 => ["'joust':1A 'duffl':2B 'bag':3B", false], 2 => ["'joust':1C 'bag':2C", false],
            3 => ["'bag':1A 'creme':2B", false], 4 => ["'joust':1A", true],
        ]);
        $this->assertNull(PostgresIndex::ids('joust', 1), 'the index is there but the shop does not use it');
        $this->useEngine('postgres');

        $this->assertSame([1, 2], PostgresIndex::ids('Joust', 1), 'a better place in the text is first, a hidden product is not found');
        $this->assertSame([1], PostgresIndex::ids('joust, DUFFLE!', 1), 'all the words');
        $this->assertSame([3], PostgresIndex::ids('crème', 1));
        $this->assertEqualsCanonicalizing([1, 2, 3], PostgresIndex::ids('bags unknownword', 1), 'no product has both, so any of them');
        $this->assertSame([], PostgresIndex::ids("' | ! & (", 1));
        $this->assertSame([], PostgresIndex::ids('the', 1), 'only a word that the index leaves out');
        $this->assertNull(PostgresIndex::ids('joust', 2), 'there is no index of this store view');
        $this->assertSame([1, 2], array_column(Search::products('joust')['items'], 'id'));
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
