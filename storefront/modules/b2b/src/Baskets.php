<?php

namespace Laragento\B2B;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;

/**
 * Groups of products that have one price or discount for a customer or a company. A product can be in many baskets, and with a configurable
 * product all its variants are in. A category in a basket is everything that is assigned to it or to its subcategories in Magento at the moment.
 *
 * $id = app(Baskets::class)->create('Bags');
 * app(Baskets::class)->add($id, ['24-MB01', '24-MB04']);
 * app(Baskets::class)->addCategories($id, [4, 20]);
 */
class Baskets
{
    public function find(int $id): ?object
    {
        return DB::table('laragento_basket')->find($id);
    }

    public function create(string $name): int
    {
        $this->check($name);

        return (int) DB::table('laragento_basket')->insertGetId(['name' => trim($name), 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function rename(int $id, string $name): void
    {
        $this->check($name, $id);
        DB::table('laragento_basket')->where('id', $id)->update(['name' => trim($name)]);
    }

    /** With its prices */
    public function remove(int $id): void
    {
        DB::transaction(function () use ($id) {
            DB::table('laragento_price')->where(['scope' => CustomerPrices::BASKET, 'target_id' => $id])->delete();
            DB::table('laragento_basket_product')->where('basket_id', $id)->delete();
            DB::table('laragento_basket_category')->where('basket_id', $id)->delete();
            DB::table('laragento_basket')->where('id', $id)->delete();
        });
    }

    /** @param string[] $skus @return string[] the ones that do not exist; then nothing is added */
    public function add(int $id, array $skus): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($skus)), 1000) as $part) {
            $found += DB::table('catalog_product_entity')->whereIn('sku', $part)->pluck('sku', 'entity_id')->all();
        }
        if ($missing = array_udiff($skus, $found, 'strcasecmp')) {
            return array_values($missing);
        }
        foreach (array_chunk(array_keys($found), 1000) as $part) {
            DB::table('laragento_basket_product')->insertOrIgnore(array_map(fn ($product) => ['basket_id' => $id, 'product_id' => $product], $part));
        }

        return [];
    }

    public function takeOut(int $id, int $product): void
    {
        DB::table('laragento_basket_product')->where(['basket_id' => $id, 'product_id' => $product])->delete();
    }

    public function products(int $id, int $limit = 1000): Collection
    {
        return DB::table('laragento_basket_product as b')->join('catalog_product_entity as e', 'e.entity_id', '=', 'b.product_id')->where('b.basket_id', $id)
            ->orderBy('e.sku')->limit($limit)->get(['e.entity_id', 'e.sku']);
    }

    /** @param int[] $categories what does not exist is left out */
    public function addCategories(int $id, array $categories): void
    {
        $known = DB::table('catalog_category_entity')->whereIntegerInRaw('entity_id', $categories)->pluck('entity_id');
        DB::table('laragento_basket_category')->insertOrIgnore($known->map(fn ($category) => ['basket_id' => $id, 'category_id' => $category])->all());
    }

    public function takeOutCategory(int $id, int $category): void
    {
        DB::table('laragento_basket_category')->where(['basket_id' => $id, 'category_id' => $category])->delete();
    }

    /** @return array<int, string> ID => "Gear / Bags" */
    public function categories(int $id): array
    {
        $chosen = DB::table('laragento_basket_category')->where('basket_id', $id)->pluck('category_id')->all();

        return array_intersect_key($this->allCategories(), array_flip($chosen));
    }

    /** @return array<int, string> ID => "Gear / Bags", as in the tree of Magento */
    public function allCategories(): array
    {
        $rows = DB::table('catalog_category_entity as c')->join('catalog_category_entity_varchar as n', 'n.entity_id', '=', 'c.entity_id')
            ->join('eav_attribute as a', fn ($join) => $join->on('a.attribute_id', '=', 'n.attribute_id')->where('a.attribute_code', 'name'))
            ->where('n.store_id', 0)->where('c.level', '>', 0)->pluck('n.value', 'c.path')->all();
        $found = [];
        foreach ($rows as $path => $name) {
            $names = [];
            for ($at = (string) $path; isset($rows[$at]); $at = substr($at, 0, (int) strrpos($at, '/'))) {
                array_unshift($names, $rows[$at]);
            }
            $found[(int) substr(strrchr("/{$path}", '/'), 1)] = implode(' / ', $names);
        }
        asort($found);

        return $found;
    }

    /**
     * @param  string[]  $names  IDs or paths: "20", "Gear / Bags", also with the root category
     * @return array<string, int> only what is there once
     */
    public function idsOfCategories(array $names): array
    {
        $names = array_unique(array_filter($names, fn ($name) => $name !== ''));
        $clean = fn (string $path) => mb_strtolower(preg_replace('~\s*/\s*~u', '/', trim($path)));
        $all = $names ? $this->allCategories() : [];
        $byPath = [];
        foreach ($all as $id => $path) {
            $path = $clean($path);
            $byPath[$path][] = $id;
            str_contains($path, '/') && $byPath[substr($path, strpos($path, '/') + 1)][] = $id;
        }
        $found = [];
        foreach ($names as $name) {
            $ids = ctype_digit((string) $name) && isset($all[(int) $name]) ? [(int) $name] : $byPath[$clean((string) $name)] ?? [];
            count($ids) === 1 && $found[$name] = $ids[0];
        }

        return $found;
    }

    /** @return array<int, int[]> ID of the product => IDs of the baskets */
    public function ofProducts(array $ids): array
    {
        $found = [];
        foreach (DB::table('laragento_basket_product')->whereIntegerInRaw('product_id', $ids)->get() as $row) {
            $found[(int) $row->product_id][] = (int) $row->basket_id;
        }
        $ofCategories = [];
        foreach (DB::table('laragento_basket_category')->get() as $row) {
            $ofCategories[(int) $row->category_id][] = (int) $row->basket_id;
        }
        $rows = $ofCategories ? DB::table('catalog_category_product as p')->join('catalog_category_entity as c', 'c.entity_id', '=', 'p.category_id')
            ->whereIntegerInRaw('p.product_id', $ids)->get(['p.product_id', 'c.path']) : [];
        foreach ($rows as $row) {
            // the path is "1/2/3/4": the category with everything above it
            $found[(int) $row->product_id] = array_merge($found[$row->product_id] ?? [], ...array_values(array_intersect_key($ofCategories, array_flip(explode('/', $row->path)))));
        }

        return array_map(fn ($baskets) => array_values(array_unique($baskets)), $found);
    }

    protected function check(string $name, int $except = 0): void
    {
        if (trim($name) === '') {
            throw new ModuleException('Write the name of the basket');
        }
        if (DB::table('laragento_basket')->where('name', trim($name))->where('id', '!=', $except)->exists()) {
            throw new ModuleException('There is such a basket already');
        }
    }
}
