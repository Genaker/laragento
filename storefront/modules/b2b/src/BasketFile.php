<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;

/**
 * What is in the baskets, as a CSV file:
 *
 *   basket,sku,category,remove
 *   Bags,24-MB01,,
 *   Bags,,Gear / Bags,
 *   Bags,24-MB04,,yes
 *
 * A basket that is not there yet is made. The category is its ID or its path in the tree. With anything in "remove" the row is taken out.
 */
class BasketFile extends CsvFile
{
    public function __construct(protected Baskets $baskets) {}

    public function columns(): array
    {
        return ['basket', 'sku', 'category', 'remove'];
    }

    protected function required(): array
    {
        return ['basket'];
    }

    protected function rows(): \Generator
    {
        $categories = $this->baskets->allCategories();
        foreach (DB::table('laragento_basket_product as p')->join('laragento_basket as b', 'b.id', '=', 'p.basket_id')->join('catalog_product_entity as e', 'e.entity_id', '=', 'p.product_id')
            ->orderBy('b.name')->orderBy('e.sku')->select(['b.name', 'e.sku'])->cursor() as $row) {
            yield [$row->name, $row->sku, null, null];
        }
        foreach (DB::table('laragento_basket_category as c')->join('laragento_basket as b', 'b.id', '=', 'c.basket_id')->orderBy('b.name')->get(['b.name', 'c.category_id']) as $row) {
            if (isset($categories[$row->category_id])) {
                yield [$row->name, null, $categories[$row->category_id], null];
            }
        }
    }

    protected function save(array $rows, ?array $owner, ?string $author): array
    {
        $products = $this->ids('catalog_product_entity', 'sku', 'entity_id', array_column($rows, 'sku'));
        $categories = $this->baskets->idsOfCategories(array_column($rows, 'category'));
        $baskets = $this->ids('laragento_basket', 'name', 'id', array_column($rows, 'basket'));
        $done = ['saved' => 0, 'removed' => 0];
        foreach ($rows as $line => $row) {
            $isProduct = $row['sku'] !== '';
            $target = $isProduct ? $products[mb_strtolower($row['sku'])] ?? null : $categories[$row['category']] ?? null;
            $mistake = match (true) {
                $row['basket'] === '' => 'write the name of the basket',
                $isProduct === ($row['category'] !== '') => 'one of the SKU and the category has to be there',
                $target === null => $isProduct ? "there is no product \"{$row['sku']}\"" : "there is no category \"{$row['category']}\", or there are two",
                default => null,
            };
            if ($mistake) {
                $this->mistake($line, $mistake);

                continue;
            }
            $table = DB::table($isProduct ? 'laragento_basket_product' : 'laragento_basket_category');
            // with a mistake all of this is rolled back
            $key = ['basket_id' => $baskets[mb_strtolower($row['basket'])] ??= $this->baskets->create($row['basket']), $isProduct ? 'product_id' : 'category_id' => $target];
            $row['remove'] === '' ? $done['saved'] += $table->insertOrIgnore($key) : $done['removed'] += $table->where($key)->delete();
        }

        return $done;
    }
}
