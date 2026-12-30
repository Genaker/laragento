<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;

/**
 * What customers and companies see, as a CSV file:
 *
 *   name,sku,category,show
 *   *,,Gear / Bags,no
 *   ACME,,Gear / Bags,yes
 *   anna@example.com,24-MB01,,no
 *   ACME,24-MB04,,
 *
 * The name is the email of a customer, a company, or * for everyone; on the page of a customer or a company it is not needed. The category is
 * its ID or its path in the tree. "show" is yes or no (1 or 0); when it is empty the row is removed.
 */
class CatalogFile extends CsvFile
{
    public function __construct(protected CustomerCatalog $catalog, protected Baskets $baskets) {}

    public function columns(): array
    {
        return ['name', 'sku', 'category', 'show', 'website'];
    }

    protected function required(): array
    {
        return ['name', 'show'];
    }

    protected function done(): void
    {
        $this->catalog->forget();
    }

    protected function rows(): \Generator
    {
        $categories = $this->baskets->allCategories();
        foreach ($this->catalog->list()->orderBy('id')->lazyById(1000) as $row) {
            yield [$row->owner === CustomerCatalog::EVERYONE ? '*' : $row->name, $row->sku, $row->scope === CustomerCatalog::CATEGORY ? $categories[$row->target_id] ?? $row->target_id : null, $row->is_shown ? 'yes' : 'no', $row->website];
        }
    }

    protected function save(array $rows, ?array $owner, ?string $author): array
    {
        $products = $this->ids('catalog_product_entity', 'sku', 'entity_id', array_column($rows, 'sku'));
        $categories = $this->baskets->idsOfCategories(array_column($rows, 'category'));
        $owners = $this->owners($rows, $owner, hasEveryone: true);
        $websites = $this->websites();
        $save = $remove = [];
        foreach ($rows as $line => $row) {
            $isProduct = $row['sku'] !== '';
            $target = $isProduct ? $products[mb_strtolower($row['sku'])] ?? null : $categories[$row['category']] ?? null;
            $show = ['yes' => true, '1' => true, 'no' => false, '0' => false, '' => null];
            $mistake = match (true) {
                ! $owners[$line] => "there is no customer or company \"{$row['name']}\", or there are two",
                $isProduct === ($row['category'] !== '') => 'one of the SKU and the category has to be there',
                $target === null => $isProduct ? "there is no product \"{$row['sku']}\"" : "there is no category \"{$row['category']}\", or there are two",
                ! array_key_exists(strtolower($row['show']), $show) => '"show" is yes or no',
                ! isset($websites[$row['website']]) => "there is no website \"{$row['website']}\"",
                default => null,
            };
            if ($mistake) {
                $this->mistake($line, $mistake);

                continue;
            }
            $key = ['owner' => $owners[$line][0], 'owner_id' => $owners[$line][1], 'website_id' => $websites[$row['website']], 'scope' => $isProduct ? CustomerCatalog::PRODUCT : CustomerCatalog::CATEGORY, 'target_id' => $target];
            $name = implode('-', $key);
            // the last one of two same rows is right
            unset($save[$name], $remove[$name]);
            $isShown = $show[strtolower($row['show'])];
            $isShown === null ? $remove[$name] = $key : $save[$name] = $key + ['is_shown' => $isShown, 'author' => $author, 'updated_at' => gmdate('Y-m-d H:i:s')];
        }
        if ($this->mistakes) {
            return [];
        }
        $save && DB::table('laragento_catalog')->upsert(array_values($save), ['owner', 'owner_id', 'website_id', 'scope', 'target_id'], ['is_shown', 'author', 'updated_at']);

        return ['saved' => count($save), 'removed' => array_sum(array_map(fn ($key) => DB::table('laragento_catalog')->where($key)->delete(), $remove))];
    }
}
