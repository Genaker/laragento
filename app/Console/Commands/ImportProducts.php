<?php

namespace App\Console\Commands;

use App\Support\EavFlattener;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laragento\Models\EavAttribute;

/**
 * A Magmi-style bulk product importer -- batched Eloquent `insert()`/
 * `upsert()`, never a per-row `Model::save()`. This is the same shape
 * (and the same fix) as every other importer in this benchmark family
 * (GoGento, gogento-rust, the plain-PDO/Magento-model PHP scripts): parse
 * CSV, resolve SKUs, bulk-insert new entities, bucket attribute values by
 * backend_type, and batch-upsert each of the 5 EAV value tables. Everything
 * is one transaction: a file with a wrong value changes nothing.
 *
 * SKUs are compared as Magento does it, without regard to letter case. When
 * the file has the same product twice, the last value wins.
 *
 * `Builder::upsert()` is the Eloquent-idiomatic way to express
 * `INSERT ... ON DUPLICATE KEY UPDATE` (`ON CONFLICT` on PostgreSQL) -- it is not a hand-rolled SQL
 * string, it is the query builder's own bulk-upsert API (Laravel 8+).
 */
class ImportProducts extends Command
{
    protected $signature = 'magmi:import
        {file : Path to the CSV file to import}
        {--batch-size=500 : Rows per batched insert/upsert statement}
        {--store=0 : Store ID to write EAV values under}
        {--attribute-set=4 : attribute_set_id assigned to newly created products}';

    protected $description = 'Magmi-style bulk product import from CSV (batched Eloquent insert/upsert, not per-row model saves)';

    private const VALUE_TABLES = [
        'varchar' => 'catalog_product_entity_varchar',
        'int' => 'catalog_product_entity_int',
        'decimal' => 'catalog_product_entity_decimal',
        'text' => 'catalog_product_entity_text',
        'datetime' => 'catalog_product_entity_datetime',
    ];

    /** Databases allow 65,535 values in one statement; a row here has at most four */
    private const MAX_BATCH_SIZE = 10000;

    public function handle(): int
    {
        $path = $this->argument('file');
        $batchSize = min(self::MAX_BATCH_SIZE, max(1, (int) $this->option('batch-size')));
        $storeId = (int) $this->option('store');
        $attributeSetId = (int) $this->option('attribute-set');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("failed to open {$path}");

            return self::FAILURE;
        }
        $handle = fopen($path, 'r');

        $header = fgetcsv($handle, 0, ',', '"', '\\');
        if ($header === false || $header === [null]) {
            fclose($handle);
            $this->error('empty CSV');

            return self::FAILURE;
        }
        // Excel puts a byte order mark before the name of the first column
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $header = array_map('trim', $header);
        $skuCol = array_search('sku', $header, true);
        if ($skuCol === false) {
            fclose($handle);
            $this->error("CSV must contain a 'sku' column");

            return self::FAILURE;
        }
        $typeCol = array_search('type_id', $header, true);

        $totalStart = microtime(true);
        $processStart = microtime(true);

        $csvRows = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if ($row !== [null]) { // an empty line
                $csvRows[] = $row;
            }
        }
        fclose($handle);
        $totalRows = count($csvRows);

        $attrs = EavAttribute::where('entity_type_id', EavFlattener::PRODUCT_ENTITY_TYPE_ID)
            ->whereIn('backend_type', array_keys(self::VALUE_TABLES))
            ->get(['attribute_id', 'attribute_code', 'backend_type'])
            ->keyBy('attribute_code');

        // key of the SKU -> the SKU as it is written in the file, and its type
        $products = [];
        foreach ($csvRows as $row) {
            $sku = trim((string) ($row[$skuCol] ?? ''));
            if ($sku === '') {
                continue;
            }
            $products[self::key($sku)] ??= [
                'sku' => $sku,
                'type_id' => ($typeCol !== false && ($row[$typeCol] ?? '') !== '') ? $row[$typeCol] : 'simple',
            ];
        }
        $processTime = microtime(true) - $processStart;

        $dbStart = microtime(true);
        [$buckets, $createdCount, $updatedCount] = DB::transaction(function () use (
            $products, $csvRows, $header, $skuCol, $attrs, $storeId, $attributeSetId, $batchSize
        ) {
            $ids = $this->findIds(array_column($products, 'sku'), $batchSize);
            $updatedCount = count($ids);

            $new = array_values(array_diff_key($products, $ids));
            if ($new) {
                $this->insertNewProducts($new, $attributeSetId, $batchSize);
                // The IDs are read back, not counted from the first one: with several database
                // servers, or on PostgreSQL, IDs of one insert are not always consecutive.
                $ids += $this->findIds(array_column($new, 'sku'), $batchSize);
            }

            $buckets = $this->collectValues($csvRows, $header, $skuCol, $attrs, $ids, $storeId);
            foreach (self::VALUE_TABLES as $type => $table) {
                $this->upsertEavTable($table, $buckets[$type], $batchSize);
            }

            return [$buckets, count($new), $updatedCount];
        });
        $dbTime = microtime(true) - $dbStart;
        $totalTime = microtime(true) - $totalStart;

        $eavTotal = array_sum(array_map('count', $buckets));

        $this->info('=== Laravel (Magmi-style) Import Performance ===');
        $this->line("Rows in CSV:    {$totalRows}");
        $this->line("Products:       {$createdCount} created, {$updatedCount} updated");
        $this->line(sprintf(
            'EAV rows:       %d (varchar=%d int=%d decimal=%d text=%d datetime=%d)',
            $eavTotal,
            count($buckets['varchar']),
            count($buckets['int']),
            count($buckets['decimal']),
            count($buckets['text']),
            count($buckets['datetime'])
        ));
        $this->line(sprintf('Total time:     %.3fs', $totalTime));
        $this->line(sprintf('  - Processing: %.3fs', $processTime));
        $this->line(sprintf('  - DB time:    %.3fs', $dbTime));
        $this->line('=================================================');

        return self::SUCCESS;
    }

    /** The same product has the same key, whatever the letter case of its SKU is */
    private static function key(string $sku): string
    {
        // the letter in front keeps PHP from turning the SKU "1001" into a number
        return 's'.mb_strtolower($sku);
    }

    /**
     * @param  string[]  $skus
     * @return array<string,int> key of the SKU -> entity_id
     */
    private function findIds(array $skus, int $batchSize): array
    {
        $ids = [];
        foreach (array_chunk($skus, $batchSize) as $chunk) {
            $rows = DB::table('catalog_product_entity')
                ->whereIn('sku', $chunk)
                ->orderByDesc('entity_id')
                ->get(['entity_id', 'sku']);
            foreach ($rows as $row) {
                $ids[self::key((string) $row->sku)] = (int) $row->entity_id;
            }
        }

        // MySQL also finds "cafe" for "café"; that is another product
        return array_intersect_key($ids, array_flip(array_map(self::key(...), $skus)));
    }

    /** @param  array<int,array{sku:string,type_id:string}>  $products */
    private function insertNewProducts(array $products, int $attributeSetId, int $batchSize): void
    {
        foreach (array_chunk($products, $batchSize) as $chunk) {
            DB::table('catalog_product_entity')->insert(array_map(
                fn (array $product) => ['attribute_set_id' => $attributeSetId] + $product,
                $chunk
            ));
        }
    }

    /**
     * Sorts the values of the file by the table they belong to. A value that is in the file twice
     * is kept once: PostgreSQL refuses to write one row twice in a statement.
     */
    private function collectValues(array $csvRows, array $header, int $skuCol, $attrs, array $ids, int $storeId): array
    {
        $buckets = array_fill_keys(array_keys(self::VALUE_TABLES), []);
        foreach ($csvRows as $row) {
            $entityId = $ids[self::key(trim((string) ($row[$skuCol] ?? '')))] ?? null;
            if ($entityId === null) {
                continue;
            }
            foreach ($header as $column => $code) {
                $attr = $attrs->get($code);
                $value = $row[$column] ?? '';
                if ($attr === null || $value === '') {
                    continue;
                }
                $buckets[$attr->backend_type]["{$entityId}-{$attr->attribute_id}"] = [
                    'entity_id' => $entityId,
                    'attribute_id' => $attr->attribute_id,
                    'store_id' => $storeId,
                    'value' => $value,
                ];
            }
        }

        return $buckets;
    }

    /**
     * Batched upsert into one of the 5 EAV value tables.
     *
     * @param  array<string,array{entity_id:int,attribute_id:int,store_id:int,value:mixed}>  $rows
     */
    private function upsertEavTable(string $table, array $rows, int $batchSize): void
    {
        foreach (array_chunk($rows, $batchSize) as $chunk) {
            DB::table($table)->upsert($chunk, ['entity_id', 'attribute_id', 'store_id'], ['value']);
        }
    }
}
