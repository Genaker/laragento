<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Catalog;
use Laragento\Modules\Categories;
use Laragento\Modules\Documents;
use Laragento\Modules\Products;
use Tests\TestCase;

/** The JSON index of PostgreSQL. A shop without its Magento module gets the same tables here, and they are gone after the test */
class DocumentsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Documents::make()->using(true);
    }

    protected function tearDown(): void
    {
        Documents::make()->using(false);
        parent::tearDown();
    }

    public function test_products_are_the_same_as_from_the_attribute_tables(): void
    {
        if (! $this->index()) {
            return;
        }
        $ids = DB::table('catalog_product_entity')->whereIn('sku', ['24-MB01', '24-MB04', 'MH01', '24-WG080', '24-WG085_Group'])->pluck('entity_id')->all();
        $read = fn () => [
            Products::make()->cards($ids), Products::make()->get('MH01', with: Products::PARTS), Products::make()->get('24-WG085_Group', with: Products::PARTS),
            Categories::make()->products(21), Categories::make()->products(3, sort: 'name'), Categories::make()->list($ids),
        ];
        $json = $read();
        Documents::make()->using(false);
        $this->assertEquals($read(), $json);
    }

    public function test_the_documents_are_read_and_the_value_of_the_store_wins(): void
    {
        if (! $this->index()) {
            return;
        }
        $id = (int) DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $name = fn () => Products::make()->cards([$id])[0]['name'] ?? null;
        DB::update("update catalog_product_json set doc = doc || '{\"name\": \"From the document\"}' where entity_id = ? and store_id = 0", [$id]);
        $this->assertSame('From the document', $name());
        DB::insert("insert into catalog_product_json (entity_id, store_id, doc) values (?, 1, '{\"name\": \"Of the store\"}')
            on conflict (entity_id, store_id) do update set doc = excluded.doc", [$id]);
        $this->assertSame('Of the store', $name());
        // an empty value of the store wins too
        DB::update("update catalog_product_json set doc = '{\"name\": null}' where entity_id = ? and store_id = 1", [$id]);
        $this->assertNull($name());
        DB::update("update catalog_product_json set doc = '{\"status\": \"2\"}' where entity_id = ? and store_id = 1", [$id]);
        $this->assertSame([], Products::make()->cards([$id]));
        Documents::make()->using(false);
        $this->assertNotContains($name(), [null, 'From the document', 'Of the store']);
    }

    public function test_the_filters_count_the_variants_from_their_documents(): void
    {
        if (! $this->index()) {
            return;
        }
        Documents::make()->using(false, forFilters: true);
        $count = fn () => collect(collect(Categories::make()->products(2)['filters'])->firstWhere('code', 'color')['options'])->firstWhere('id', 49)['count'] ?? 0;
        $read = fn () => [
            Categories::make()->products(2), Categories::make()->products(2, ['color' => [49, 50], 'size' => [167]]), Categories::make()->filters(21),
            Categories::make()->products(2, ['price' => [40, 60]], '-price'),
        ];
        $json = $read();
        $before = $count();
        Documents::make()->using(false);
        $this->assertEquals($read(), $json);
        Documents::make()->using(false, forFilters: true);

        // all black variants of one product are switched off, one of them only in this store view
        $main = (int) DB::table('catalog_product_entity')->where('sku', 'MH01')->value('entity_id');
        $variants = DB::table('catalog_product_json as d')->join('catalog_product_super_link as l', 'l.product_id', '=', 'd.entity_id')
            ->where('l.parent_id', $main)->where('d.store_id', 0)->whereRaw("d.doc->>'color' = '49'")->pluck('d.entity_id')->all();
        $this->assertNotEmpty($variants);
        $first = array_shift($variants);
        DB::table('catalog_product_json')->whereIn('entity_id', $variants)->where('store_id', 0)->update(['doc' => DB::raw("doc || '{\"status\": \"2\"}'")]);
        $this->assertSame($before, $count());
        DB::insert("insert into catalog_product_json (entity_id, store_id, doc) values (?, 1, '{\"status\": \"2\"}')", [$first]);
        $this->assertSame($before - 1, $count());

        // the variant is back, and an empty color of the store hides its black
        DB::update("update catalog_product_json set doc = '{\"color\": null}' where entity_id = ? and store_id = 1", [$first]);
        $this->assertSame($before - 1, $count());
        DB::update("update catalog_product_json set doc = '{\"name\": \"Only a name\"}' where entity_id = ? and store_id = 1", [$first]);
        $this->assertSame($before, $count());
    }

    public function test_the_row_of_a_main_product_has_the_options_of_its_variants(): void
    {
        if (! $this->index()) {
            return;
        }
        $this->merged();
        $lists = fn () => [Categories::make()->products(2), Categories::make()->products(2, ['color' => [49, 50], 'size' => [167]]), Categories::make()->filters(21)];
        $count = fn () => collect(collect(Categories::make()->products(2)['filters'])->firstWhere('code', 'color')['options'])->firstWhere('id', 49)['count'] ?? 0;
        Documents::make()->using(false);
        $tables = $lists();
        Documents::make()->using(false, forFilters: true);
        $this->assertEquals($tables, $lists());
        $before = $count();

        // the row is really read, and the whole one of the store wins
        $main = (int) DB::table('catalog_product_entity')->where('sku', 'MH01')->value('entity_id');
        $row = Documents::make()->merged([$main], ['color'], 1)[$main];
        $this->assertContains(49, $row['options']['color']);
        // its enabled variants come with it, and a variant that no list shows has no row
        Documents::make()->using(false);
        Cache::make()->newRequest();
        $this->assertSame(Catalog::make()->children([$main], 'configurable', 1)[$main], $row['variants']);
        Documents::make()->using(false, forFilters: true);
        $this->assertSame([], Documents::make()->merged([$row['variants'][0]], ['color'], 1));
        // so the cards of a category do not ask for the variants again
        Cache::make()->newRequest();
        $asked = 0;
        DB::listen(function ($query) use (&$asked) {
            $asked += (int) (str_contains($query->sql, 'catalog_product_super_link') && ! str_contains($query->sql, 'final_price'));
        });
        Categories::make()->products(2);
        $this->assertSame(0, $asked);
        DB::insert("insert into catalog_product_json_filter (entity_id, store_id, doc) values (?, 1, '{\"color\": [50]}')", [$main]);
        $this->assertSame($before - 1, $count());
        DB::table('catalog_product_json_filter')->where('entity_id', $main)->where('store_id', 1)->delete();

        // a product without a row, and one with a variant that is not on this website, are counted from the variants
        $variants = DB::table('catalog_product_super_link as l')->join('catalog_product_json as d', 'd.entity_id', '=', 'l.product_id')->where('l.parent_id', $main)
            ->where('d.store_id', 0)->whereRaw("d.doc->>'color' = '49'")->pluck('l.product_id')->all();
        DB::table('catalog_product_website')->whereIn('product_id', $variants)->delete();
        $this->assertSame($before - 1, $count());
        DB::table('catalog_product_json_filter')->where('entity_id', '<>', $main)->delete();
        $this->assertSame($before - 1, $count());
    }

    public function test_rows_of_main_products_that_nobody_keeps_current_are_not_read(): void
    {
        if (! $this->index()) {
            return;
        }
        $this->merged();
        Documents::make()->using(false, forFilters: true);
        $id = (int) DB::table('catalog_product_entity')->where('sku', 'MH01')->value('entity_id');
        $isRead = function () use ($id) {
            Cache::make()->newRequest();

            return (bool) Documents::make()->merged([$id], ['color'], 1);
        };
        $this->assertTrue($isRead());
        $this->assertSame([], Documents::make()->merged([$id], ['color', 'an_attribute_that_is_not_there'], 1));
        DB::table('indexer_state')->where('indexer_id', Documents::TABLE)->update(['status' => 'working']);
        $this->assertFalse($isRead());
        DB::table('indexer_state')->where('indexer_id', Documents::TABLE)->update(['status' => 'valid']);
        DB::statement('drop trigger pgflatindex_link_insert on catalog_product_super_link');
        $this->assertFalse($isRead());
    }

    public function test_an_index_that_is_not_kept_current_is_not_read(): void
    {
        if (! $this->index()) {
            return;
        }
        $this->assertArrayHasKey('name', Documents::make()->codes());
        DB::table('indexer_state')->where('indexer_id', Documents::TABLE)->update(['status' => 'invalid']);
        $this->assertSame([], Documents::make()->codes());
        DB::table('indexer_state')->where('indexer_id', Documents::TABLE)->update(['status' => 'valid']);
        $this->assertNotSame([], Documents::make()->codes());
        DB::statement('drop trigger pgflatindex_varchar_update on catalog_product_entity_varchar');
        $this->assertSame([], Documents::make()->codes());
    }

    public function test_it_is_asked_once_whether_the_index_is_built(): void
    {
        if (! $this->index()) {
            return;
        }
        Cache::make()->using(cache()->store('array'));
        Cache::make()->clear();
        usleep(1000);
        try {
            $this->assertNotSame([], Documents::make()->codes());
            $queries = [];
            DB::listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });
            Cache::make()->newRequest();
            $this->assertNotSame([], Documents::make()->codes());
            $this->assertSame([], array_filter($queries, fn ($sql) => str_contains($sql, 'indexer_state')));
            // another choice of the attributes in the settings of Magento
            DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'catalog/frontend/product_json_exclude'], ['value' => 'color']);
            DB::table('indexer_state')->where('indexer_id', Documents::TABLE)->update(['status' => 'invalid']);
            Cache::make()->newRequest();
            $this->assertSame([], Documents::make()->codes());
        } finally {
            Cache::make()->using(null);
        }
    }

    public function test_without_the_index_the_tables_are_read(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('drop table if exists catalog_product_json_attribute cascade');
        }
        $this->assertSame([], Documents::make()->codes());
        $this->assertSame('24-MB01', Products::make()->get('24-MB01')['sku']);
    }

    /** The rows of the main products as the module makes them, unless the shop has them */
    private function merged(): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'catalog/frontend/product_json_filters'], ['value' => 1]);
        Cache::make()->newRequest();
        if (DB::scalar("select to_regclass('catalog_product_json_filter')")) {
            return;
        }
        DB::statement('alter table catalog_product_json_attribute add column if not exists is_filter boolean not null default false');
        DB::statement("update catalog_product_json_attribute a set is_filter = true from catalog_eav_attribute c join eav_attribute e using (attribute_id)
            where c.attribute_id = a.attribute_id and c.is_filterable > 0 and e.frontend_input in ('select', 'multiselect', 'boolean')");
        DB::statement("create table catalog_product_json_filter as with v as (
                select entity_id, doc from catalog_product_json where store_id = 0
                union all select l.parent_id, d.doc from catalog_product_super_link l join catalog_product_json d on d.entity_id = l.product_id and d.store_id = 0 and d.doc->>'status' = '1'
            ), o as (select distinct v.entity_id, a.attribute_code as code, x::int as option from v cross join catalog_product_json_attribute a
                cross join lateral unnest(string_to_array(v.doc->>a.attribute_code, ',')) x where a.is_filter and x <> ''),
            c as (select entity_id, code, jsonb_agg(option) as options from o group by 1, 2)
            select entity_id, 0 as store_id, jsonb_object_agg(code, options) as doc, coalesce((select array_agg(l.product_id order by l.link_id)
                from catalog_product_super_link l join catalog_product_json d on d.entity_id = l.product_id and d.store_id = 0 and d.doc->>'status' = '1'
                where l.parent_id = c.entity_id), '{}') as variants
            from c where not exists (select 1 from catalog_product_super_link l join catalog_product_json d on d.entity_id = l.product_id and d.store_id = 0
                and d.doc->>'visibility' = '1' where l.product_id = c.entity_id) group by 1");
        DB::unprepared('create or replace function laragento_test_nothing() returns trigger language plpgsql as $$ begin return null; end $$');
        foreach (['filter' => 'catalog_product_json', 'link' => 'catalog_product_super_link'] as $name => $table) {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::statement("create trigger pgflatindex_{$name}_{$event} after {$event} on {$table} execute function laragento_test_nothing()");
            }
        }
        DB::statement('create trigger pgflatindex_filter_attribute after delete on eav_attribute execute function laragento_test_nothing()');
    }

    /** The index as the Magento module makes it, unless the shop has it; false on MySQL, where the setting changes nothing */
    private function index(): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->assertSame([], Documents::make()->codes());
            $this->assertSame('24-MB01', Products::make()->get('24-MB01')['sku']);

            return false;
        }
        if (DB::scalar("select to_regclass('catalog_product_json')")) {
            return true;
        }
        DB::statement('create table catalog_product_json (entity_id bigint, store_id smallint, doc jsonb not null, primary key (entity_id, store_id))');
        DB::statement('create table catalog_product_json_attribute (attribute_id bigint primary key, attribute_code text not null)');
        DB::statement("insert into catalog_product_json_attribute select attribute_id, attribute_code from eav_attribute
            where entity_type_id = 4 and backend_type <> 'static' and attribute_code <> 'description'");
        DB::statement('create function laragento_test_nothing() returns trigger language plpgsql as $$ begin return null; end $$');
        $values = ['select entity_id, 0 as store_id, null as code, null as value from catalog_product_entity'];
        foreach (['int', 'varchar', 'decimal', 'text', 'datetime'] as $type) {
            $values[] = "select v.entity_id, v.store_id, a.attribute_code, v.value::text from catalog_product_entity_{$type} v join catalog_product_json_attribute a using (attribute_id)";
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::statement("create trigger pgflatindex_{$type}_{$event} after {$event} on catalog_product_entity_{$type} execute function laragento_test_nothing()");
            }
        }
        DB::statement('create trigger pgflatindex_product_insert after insert on catalog_product_entity execute function laragento_test_nothing()');
        DB::statement("insert into catalog_product_json select entity_id, store_id, coalesce(jsonb_object_agg(code, value) filter (where code is not null), '{}')
            from (".implode(' union all ', $values).') v group by 1, 2');
        DB::table('indexer_state')->updateOrInsert(['indexer_id' => Documents::TABLE], ['status' => 'valid', 'updated' => now(), 'hash_config' => '']);

        return true;
    }
}
