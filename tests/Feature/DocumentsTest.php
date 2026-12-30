<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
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
