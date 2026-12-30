<?php

namespace Laragento\Modules;

use Illuminate\Database\QueryException;

/**
 * The JSON index of PostgreSQL (the Magento module Genaker_PgFlatIndex): the attributes of a product in one document, which triggers write when
 * the product is saved. With it lists, product pages and filters read one table instead of five:
 *
 * Documents::make()->using(true);
 *
 * A variant of a configurable product has a document of its own, as every product. The filters of a category can count the options of the
 * variants from there, also when the other attributes are read from their tables: Documents::make()->using(false, forFilters: true);
 * When the module also keeps the options of all variants together in one row of the main product (its setting "Index the Options for Filters"),
 * that row is read, which is many times faster in a category with thousands of variants.
 *
 * Without the module, on MySQL, while the index waits for a reindex or without its triggers, everything comes from the attribute tables as before.
 * So do the attributes that are not in the documents, such as the description.
 */
class Documents extends Module
{
    public const TABLE = 'catalog_product_json';

    /** The options of a product and its variants in one row, when the module keeps them */
    public const MERGED = 'catalog_product_json_filter';

    private const MERGED_TRIGGERS = [
        'pgflatindex_filter_insert', 'pgflatindex_filter_update', 'pgflatindex_filter_delete', 'pgflatindex_filter_attribute',
        'pgflatindex_link_insert', 'pgflatindex_link_update', 'pgflatindex_link_delete',
    ];

    /** The attribute tables that its triggers follow */
    private const TYPES = ['int', 'varchar', 'decimal', 'text', 'datetime'];

    private bool $isOn = false;

    private bool $isForFilters = false;

    public function using(bool $isOn, bool $forFilters = false): void
    {
        $this->isOn = $isOn;
        $this->isForFilters = $forFilters;
    }

    /** @return array<string, int> codes of the attributes that can be read from the documents now, as keys */
    public function codes(): array
    {
        return $this->isOn ? $this->kept() : [];
    }

    /**
     * The options of products together with those of their enabled variants, on any website, and these variants in the order of their links
     *
     * @param  int[]  $ids
     * @param  string[]  $codes
     * @return array<int, array{options: array<string, int[]>, variants: int[]}> by the ID; a product that is not here has to be counted
     *                                                                           from options(): a variant that no list shows has no row
     */
    public function merged(array $ids, array $codes, int $storeId): array
    {
        if (! $ids || ! $this->isForFilters || ! $this->kept() || array_diff_key(array_flip($codes), $this->mergedCodes())) {
            return [];
        }
        $table = $this->db()->getTablePrefix().self::MERGED;
        $found = [];
        try {
            foreach (array_chunk(array_map('intval', $ids), 5000) as $part) {
                // the document of a store is whole and comes last
                foreach ($this->db()->select("select entity_id, doc, variants from {$table} where entity_id = any(?::bigint[]) and store_id = any(?::smallint[]) order by store_id",
                    ['{'.implode(',', $part).'}', '{'.implode(',', array_unique([0, $storeId])).'}']) as $row) {
                    $found[$row->entity_id] = $row;
                }
            }
        } catch (QueryException $e) {
            // 42703: the rows of a module that does not keep the variants yet
            if (! in_array($e->getCode(), ['42P01', '42703'], true)) {
                throw $e;
            }
            // Magento has just switched these rows off and removed the table
            Cache::make()->put(Cache::CONFIG, 'documents.merged', [], ['eav']);

            return [];
        }

        return array_map(fn ($row) => [
            'options' => json_decode($row->doc, true),
            'variants' => $row->variants === '{}' ? [] : array_map('intval', explode(',', trim($row->variants, '{}'))),
        ], $found);
    }

    /** @return array<string, int> codes of the attributes that are in the rows of the main products */
    protected function mergedCodes(): array
    {
        return Cache::make()->once('documents.merged', function () {
            if (! Settings::make()->isOn('catalog/frontend/product_json_filters')) {
                return [];
            }
            if ($kept = Cache::make()->get(Cache::CONFIG, 'documents.merged')) {
                return $kept['value'];
            }
            $started = microtime(true);
            $prefix = $this->db()->getTablePrefix();
            $tables = array_map(fn ($table) => $prefix.$table, [self::TABLE, 'catalog_product_super_link', 'eav_attribute']);
            $names = "'".implode("','", self::MERGED_TRIGGERS)."'";
            $isBuilt = $this->db()->selectOne("select to_regclass(?) is not null and (select count(*) from pg_trigger where tgenabled <> 'D'
                and tgname in ({$names}) and tgrelid in (to_regclass(?), to_regclass(?), to_regclass(?))) = ? as yes",
                [$prefix.self::MERGED, ...$tables, count(self::MERGED_TRIGGERS)])->yes;
            // while they are made, some have no options yet
            if (! $isBuilt || ! $this->table('indexer_state')->where('indexer_id', self::TABLE)->where('status', 'valid')->exists()) {
                return [];
            }
            $codes = array_flip($this->table(self::TABLE.'_attribute')->where('is_filter', true)->pluck('attribute_code')->all());
            Cache::make()->put(Cache::CONFIG, 'documents.merged', $codes, ['eav'], $started);

            return $codes;
        });
    }

    /**
     * The options that products have, for counting the filters: one row a product, with the numbers as they are saved, "49" or "8,13"
     *
     * @param  int[]  $ids
     * @param  string[]  $codes
     * @return object[]|null with id, status and o0, o1... in the order of the codes; null when the documents cannot be read
     */
    public function options(array $ids, array $codes, int $storeId): ?array
    {
        if (! $this->isForFilters || array_diff_key(array_flip([...$codes, 'status']), $this->kept())) {
            return null;
        }
        $table = $this->db()->getTablePrefix().self::TABLE;
        $names = $columns = [];
        foreach (['status', ...array_values($codes)] as $place => $code) {
            $names[] = $name = $place ? 'o'.($place - 1) : 'status';
            $code = "'".str_replace("'", "''", $code)."'";
            // an empty value of the store hides the value for all stores, so it must differ from no value
            $columns[] = "coalesce(doc->>{$code}, case when store_id <> 0 and jsonb_exists(doc, {$code}) then '' end) as {$name}";
        }
        $columns = implode(', ', $columns);
        $rows = [];
        foreach (array_chunk(array_map('intval', $ids), 5000) as $part) {
            // Both documents of a product by the primary key. A join of the second one is slow when every product has values of the store
            $ofStore = $found = [];
            foreach ($this->db()->select("select entity_id as id, store_id, {$columns} from {$table} where entity_id = any(?::bigint[]) and store_id = any(?::smallint[])",
                ['{'.implode(',', $part).'}', '{'.implode(',', array_unique([0, $storeId])).'}']) as $row) {
                $row->store_id ? $ofStore[] = $row : $found[$row->id] = $row;
            }
            foreach ($ofStore as $row) {
                foreach (isset($found[$row->id]) ? $names : [] as $name) {
                    $found[$row->id]->$name = $row->$name ?? $found[$row->id]->$name;
                }
            }
            array_push($rows, ...array_values($found));
        }

        return $rows;
    }

    /** @return array<string, int> */
    protected function kept(): array
    {
        if ($this->db()->getDriverName() !== 'pgsql') {
            return [];
        }

        return Cache::make()->once('documents', function () {
            $settings = Settings::make();
            if (! $settings->isOn('catalog/frontend/product_json') && $settings->get('catalog/frontend/product_json') !== null) {
                return [];
            }
            // the triggers keep the documents current, so whether the index is built is asked once and not on every page. After a change of
            // what is in the documents it is asked again
            $key = 'documents.'.$settings->get('catalog/frontend/product_json_exclude');
            if ($kept = Cache::make()->get(Cache::CONFIG, $key)) {
                return $kept['value'];
            }
            $started = microtime(true);
            if (! $this->isBuilt()) {
                return [];
            }
            $codes = array_flip($this->table(self::TABLE.'_attribute')->pluck('attribute_code')->all());
            Cache::make()->put(Cache::CONFIG, $key, $codes, ['eav'], $started);

            return $codes;
        });
    }

    /** Without the triggers nobody writes the documents, whatever the index says */
    protected function isBuilt(): bool
    {
        $prefix = $this->db()->getTablePrefix();
        $tables = [$prefix.'catalog_product_entity', ...array_map(fn ($type) => "{$prefix}catalog_product_entity_{$type}", self::TYPES)];
        // an insert, an update and a delete of every attribute table, and a new product
        $triggers = count(self::TYPES) * 3 + 1;

        return $this->table('indexer_state')->where('indexer_id', self::TABLE)->where('status', 'valid')
            ->whereRaw('to_regclass(?) is not null', [$prefix.self::TABLE.'_attribute'])
            ->whereRaw("(select count(*) from pg_trigger where tgenabled <> 'D' and tgname like 'pgflatindex%' and tgrelid in ("
                .implode(', ', array_fill(0, count($tables), 'to_regclass(?)')).")) = {$triggers}", $tables)
            ->exists();
    }
}
