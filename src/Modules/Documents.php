<?php

namespace Laragento\Modules;

/**
 * The JSON index of PostgreSQL (the Magento module Genaker_PgFlatIndex): the attributes of a product in one document, which triggers write when
 * the product is saved. With it lists, product pages and filters read one table instead of five:
 *
 * Documents::make()->using(true);
 *
 * A variant of a configurable product has a document of its own, as every product. The filters of a category can count the options of the
 * variants from there, also when the other attributes are read from their tables: Documents::make()->using(false, forFilters: true);
 *
 * Without the module, on MySQL, while the index waits for a reindex or without its triggers, everything comes from the attribute tables as before.
 * So do the attributes that are not in the documents, such as the description.
 */
class Documents extends Module
{
    public const TABLE = 'catalog_product_json';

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
        $columns = '';
        foreach (array_values($codes) as $place => $code) {
            $columns .= ", d.doc->>'".str_replace("'", "''", $code)."' as o{$place}";
        }
        $rows = [];
        foreach (array_chunk(array_map('intval', $ids), 5000) as $part) {
            // the document of the store has only its own values, and an empty one hides the value for all stores too
            array_push($rows, ...$this->db()->select("select d.id, d.doc->>'status' as status{$columns} from (
                select a.entity_id as id, case when s.doc is null then a.doc else a.doc || s.doc end as doc from {$table} a
                left join {$table} s on s.entity_id = a.entity_id and s.store_id = ? and s.store_id <> 0
                where a.store_id = 0 and a.entity_id = any(?::bigint[])) d", [$storeId, '{'.implode(',', $part).'}']));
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
