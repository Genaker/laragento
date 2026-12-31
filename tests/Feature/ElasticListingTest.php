<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laragento\Events\CatalogFound;
use Laragento\Modules\Categories;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Search;
use Laragento\Search\ElasticEngine;
use Laragento\Search\ElasticListing;
use Laragento\Search\ElasticServer;
use Tests\TestCase;

/** Lists of products and the counts of their filters from the index of Magento; the server is not a real one here */
class ElasticListingTest extends TestCase
{
    use DatabaseTransactions;

    private const BLACK = 49;

    private object $server;

    /** @var int[] */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new class extends ElasticServer
        {
            public array $sent = [];

            public ?array $answer = null;

            public function send(string $method, string $path, array|string|null $body = null, ?float $seconds = null): ?array
            {
                $this->sent[] = [$path, json_decode(json_encode($body), true)];

                return $this->answer;
            }
        };
        $this->app->instance(ElasticServer::class, $this->server);
        DB::table('core_config_data')->where('path', 'like', 'catalog/search/%')->delete();
        foreach (['engine' => 'opensearch', 'opensearch_index_prefix' => 'shop'] as $path => $value) {
            DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => "catalog/search/{$path}", 'value' => $value]);
        }
        $this->ids = array_map(fn ($sku) => (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id'), ['MH01', '24-MB04']);
        Categories::make()->using(new ElasticListing);
    }

    protected function tearDown(): void
    {
        Categories::make()->using(null);
        Search::make()->using(null);
        parent::tearDown();
    }

    public function test_a_category_with_its_filters_is_one_question(): void
    {
        $this->server->answer = $this->answer(26, ['size' => [[167, 9]], 'new' => [[1, 4], [0, 22]]], ['color' => [[self::BLACK, 26], [50, 30]]]);
        $found = Categories::make()->products(21, ['color' => [self::BLACK], 'price' => [20, 60]], '-price', 2);
        $this->assertCount(1, $this->server->sent);
        [$path, $question] = $this->server->sent[0];
        $this->assertSame('shop_product_1/_search', $path);
        $this->assertSame([12, 12], [$question['from'], $question['size']]);
        $this->assertSame(['price_0_1' => ['order' => 'desc', 'missing' => '_last']], $question['sort'][0]);
        $this->assertContains(['term' => ['category_ids' => 21]], $question['query']['bool']['filter']);
        // the filters do not touch the query, or the other colors would have no counts
        $color = ['terms' => ['color' => [self::BLACK]]];
        $this->assertStringNotContainsString('color', json_encode($question['query']));
        $this->assertContains($color, $question['post_filter']['bool']['filter']);
        $this->assertCount(2, $question['aggs']['all']['filter']['bool']['filter']);
        $this->assertNotContains($color, $question['aggs']['own_color']['filter']['bool']['filter']);
        $this->assertSame([$color], $question['aggs']['price']['filter']['bool']['filter']);

        $this->assertSame([26, 2, 3], [$found['total'], $found['page'], $found['pages']]);
        $this->assertSame($this->ids, array_column($found['items'], 'id'));
        $this->assertEquals(['min' => 22, 'max' => 77], $found['price']);
        $filters = array_column($found['filters'], null, 'code');
        $this->assertEquals([self::BLACK => [26, true], 50 => [30, false]], array_map(fn ($one) => [$one['count'], $one['is_chosen']], array_column($filters['color']['options'], null, 'id')));
        $this->assertSame(['No', 'Yes'], array_column($filters['new']['options'], 'label'));
        $this->assertSame('S', $filters['size']['options'][0]['label']);
    }

    public function test_the_tables_answer_when_the_index_cannot(): void
    {
        $tables = $this->fromTables(fn () => Categories::make()->products(21));
        // no answer, no such index, and one that is not filled
        foreach ([null, ['error' => ['type' => 'index_not_found_exception']], $this->answer(0, [], [], 0)] as $answer) {
            $this->server->answer = $answer;
            $this->assertEquals($tables, Categories::make()->products(21));
        }
        $this->assertCount(3, $this->server->sent);
        // the index has no order for this one
        $this->server->answer = $this->answer(26, [], []);
        $this->assertEquals($this->fromTables(fn () => Categories::make()->products(21, sort: 'new')), Categories::make()->products(21, sort: 'new'));
        $this->assertCount(3, $this->server->sent);
        // something hides products from this customer
        Event::listen(CatalogFound::class, fn () => null);
        $this->assertEquals($tables, Categories::make()->products(21));
        $this->assertCount(3, $this->server->sent);
    }

    public function test_a_page_after_the_last_one_is_the_last_one(): void
    {
        $this->server->answer = $this->answer(26, [], []);
        $this->assertSame(3, Categories::make()->products(21, page: 99)['page']);
        $this->assertSame([1176, 24], array_map(fn ($sent) => $sent[1]['from'], $this->server->sent));
    }

    public function test_a_filter_that_is_not_there(): void
    {
        $this->expectException(ModuleException::class);
        Categories::make()->products(21, ['nothing' => [1]]);
    }

    public function test_search_with_filters_is_one_question_too(): void
    {
        Search::make()->using(new ElasticEngine);
        $this->server->answer = $this->answer(2, [], ['color' => [[self::BLACK, 2]]]);
        $found = Search::make()->products('black hoodie', ['color' => [self::BLACK]]);
        $this->assertSame([2, $this->ids], [$found['total'], array_column($found['items'], 'id')]);
        $this->assertCount(1, $this->server->sent);
        $question = $this->server->sent[0][1];
        $this->assertSame(['black hoodie', 'and'], [$question['query']['bool']['must']['multi_match']['query'], $question['query']['bool']['must']['multi_match']['operator']]);
        $this->assertSame('_score', $question['sort'][0]);
    }

    public function test_products_with_the_same_place_are_sorted_by_the_number_of_their_id(): void
    {
        $this->server->answer = $this->answer(26, [], []);
        Categories::make()->products(21);
        Categories::make()->products(21, sort: 'position,-id');
        foreach (['asc', 'desc'] as $place => $direction) {
            // "10" is before "2" in a text
            $last = $this->server->sent[$place][1]['sort'][1]['_script'];
            $this->assertSame(['number', $direction], [$last['type'], $last['order']]);
        }
        $ids = fn (string $sort) => array_column($this->fromTables(fn () => Categories::make()->products(4, sort: $sort, perPage: 100, fields: 'items.id'))['items'], 'id');
        $this->assertGreaterThan(5, count($ids('position,-id')));
        $places = DB::table('catalog_category_product')->where('category_id', 4)->pluck('position', 'product_id');
        $sorted = fn (array $ids, int $sign) => collect($ids)->sort(fn ($a, $b) => [$places[$a], $sign * $a] <=> [$places[$b], $sign * $b])->values()->all();
        $this->assertSame($sorted($ids('position'), 1), $ids('position'));
        $this->assertSame($sorted($ids('position,-id'), -1), $ids('position,-id'));
    }

    public function test_numbers_that_only_who_asks_for_them_gets(): void
    {
        $fields = ['total', 'steps', 'categories', 'narrowed'];
        $tables = $this->fromTables(fn () => Categories::make()->products(21, ['color' => [self::BLACK]], fields: $fields));
        $this->assertSame($tables['total'], array_sum($tables['steps']));
        $this->assertSame($tables['total'], $tables['categories'][21]);
        $colors = array_column(array_column($tables['narrowed'], null, 'code')['color']['options'], 'count', 'id');
        // everything that is left is black
        $this->assertSame($tables['total'], $colors[self::BLACK]);
        $this->assertSame($tables['total'], max($colors));
        $this->assertArrayNotHasKey('steps', $this->fromTables(fn () => Categories::make()->products(21)));

        $this->server->answer = $this->answer(26, ['color' => [[self::BLACK, 26], [50, 11]]], []);
        $this->server->answer['aggregations']['all'] += ['#steps' => ['buckets' => [['key' => 29.0, 'doc_count' => 20], ['key' => 45.0, 'doc_count' => 6]]], '#categories' => ['buckets' => [['key' => 21, 'doc_count' => 26]]]];
        $found = Categories::make()->products(21, ['color' => [self::BLACK]], fields: $fields);
        $this->assertSame([[29 => 20, 45 => 6], [21 => 26]], [$found['steps'], $found['categories']]);
        $this->assertSame([self::BLACK => 26, 50 => 11], array_column(array_column($found['narrowed'], null, 'code')['color']['options'], 'count', 'id'));
    }

    public function test_several_categories_are_one_request(): void
    {
        $one = $this->answer(26, [], []);
        $this->server->answer = ['responses' => [$one, ['error' => 'no such index'], array_replace_recursive($one, ['aggregations' => ['all' => ['doc_count' => 5]]])]];
        $found = Categories::make()->productsOfMany([21, 4, 23, 21], perPage: 2, fields: ['items.id', 'total']);
        $this->assertCount(1, $this->server->sent);
        $this->assertStringEndsWith('/_msearch', $this->server->sent[0][0]);
        $lines = explode("\n", trim($this->server->sent[0][1]));
        $this->assertSame([[21], [4], [23]], array_map(fn ($line) => [json_decode($line, true)['query']['bool']['filter'][0]['term']['category_ids']], [$lines[1], $lines[3], $lines[5]]));
        $this->assertSame([21, 4, 23], array_keys($found));
        $this->assertSame([26, 5], [$found[21]['total'], $found[23]['total']]);
        $this->assertSame($this->ids, array_column($found[21]['items'], 'id'));
        // the one without an answer is read from the tables
        $this->assertSame($this->fromTables(fn () => Categories::make()->products(4, perPage: 2, fields: ['items.id', 'total'])), $found[4]);
    }

    public function test_only_the_ids_are_the_same_products(): void
    {
        $of = fn (string $fields) => array_column($this->fromTables(fn () => Categories::make()->products(4, perPage: 100, fields: $fields))['items'], 'id');
        $this->assertNotEmpty($of('items.id'));
        $this->assertSame($of('items'), $of('items.id'));
    }

    public function test_a_list_of_products_with_another_visibility(): void
    {
        $id = $this->ids[0];
        $attribute = DB::table('eav_attribute')->where('attribute_code', 'visibility')->where('entity_type_id', 4)->value('attribute_id');
        DB::table('catalog_product_entity_int')->where('entity_id', $id)->where('attribute_id', $attribute)->update(['value' => 2]);
        $list = fn (array $more) => $this->fromTables(fn () => Categories::make()->list($this->ids, ...$more))['total'];
        // "Catalog" is not found by a search
        $this->assertSame([1, 2], [$list([]), $list(['visibility' => [2, 4]])]);
    }

    private function fromTables(\Closure $read): array
    {
        Categories::make()->using(null);
        $found = $read();
        Categories::make()->using(new ElasticListing);

        return $found;
    }

    /** What the server says. @param array $all code => list of [option, count], $own the same for the chosen filters */
    private function answer(int $total, array $all, array $own, ?int $found = null): array
    {
        $buckets = fn (array $options) => ['buckets' => array_map(fn ($one) => ['key' => $one[0], 'doc_count' => $one[1]], $options)];
        $groups = [
            'found' => ['doc_count' => $found ?? 100],
            'price' => ['doc_count' => $total, 'price' => ['count' => $total, 'min' => $total ? 22 : null, 'max' => $total ? 77 : null]],
            'all' => ['doc_count' => $total] + array_map($buckets, $all + array_fill_keys(array_keys(array_diff_key(Categories::make()->filterable(), $own)), [])),
        ];
        foreach ($own as $code => $options) {
            $groups["own_{$code}"] = ['doc_count' => 40, $code => $buckets($options)];
        }

        return ['hits' => ['hits' => array_map(fn ($id) => ['_id' => (string) $id], $this->ids)], 'aggregations' => $groups];
    }
}
