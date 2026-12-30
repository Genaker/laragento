<?php

namespace Laragento\Modules;

/**
 * The JSON index of PostgreSQL (the Magento module Genaker_PgFlatIndex): the attributes of a product in one document, which triggers write when
 * the product is saved. With it lists, product pages and filters read one table instead of five:
 *
 * Documents::make()->using(true);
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

    public function using(bool $isOn): void
    {
        $this->isOn = $isOn;
    }

    /** @return array<string, int> codes of the attributes that can be read from the documents now, as keys */
    public function codes(): array
    {
        if (! $this->isOn || $this->db()->getDriverName() !== 'pgsql') {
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
