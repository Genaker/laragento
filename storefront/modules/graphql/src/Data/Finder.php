<?php

namespace Laragento\GraphQl\Data;

use Illuminate\Database\Query\Builder;
use Laragento\Modules\Cache;
use Laragento\Modules\Module;

/** Products and categories by what a question asks for: an attribute, a category, a store */
class Finder extends Module
{
    /**
     * IDs whose attribute is one of these values, or has all these words
     *
     * @param  string  $entity  product or category
     * @param  string[]  $values
     * @return int[]
     */
    public function having(string $entity, string $code, array $values, int $storeId, bool $isMatch = false): array
    {
        $attribute = Attributes::make()->all("catalog_{$entity}")[$code] ?? null;
        $table = "catalog_{$entity}_entity";
        $isText = fn (Builder $query, string $column) => $query->where(function (Builder $any) use ($values, $isMatch, $column) {
            foreach ($values as $value) {
                $isMatch ? $any->orWhereRaw("LOWER({$column}) LIKE ?", ['%'.implode('%', array_map(fn ($word) => addcslashes($word, '%_\\'), preg_split('/\s+/', mb_strtolower(trim($value))))).'%'])
                    : $any->orWhere($column, $value);
            }
        });
        if (! $values) {
            return [];
        }
        if ($code === 'sku') {
            return $this->ids($isText($this->table($table), 'sku')->orderBy('entity_id')->pluck('entity_id'));
        }
        if (! $attribute || $attribute['backend'] === 'static') {
            return [];
        }
        if ($attribute['input'] === 'multiselect') {
            $rows = $this->ofAttribute($table, $attribute, $storeId)->get(['v.entity_id', 'v.value'])
                ->filter(fn ($row) => (bool) array_intersect(explode(',', (string) $row->value), $values));

            return $this->ids($rows->pluck('entity_id'));
        }
        if ($attribute['backend'] === 'int') {
            // a text in the place of a number is an error for PostgreSQL
            $values = array_map('intval', array_filter($values, 'is_numeric'));
        }

        return $values ? $this->ids($isText($this->ofAttribute($table, $attribute, $storeId), 'v.value')->orderBy('v.entity_id')->pluck('v.entity_id')) : [];
    }

    /** The values of the store, and the common ones where the store has none */
    private function ofAttribute(string $table, array $attribute, int $storeId): Builder
    {
        $values = "{$table}_{$attribute['backend']}";

        return $this->table("{$values} as v")->where('v.attribute_id', $attribute['id'])
            ->where(fn ($one) => $one->where('v.store_id', $storeId)->orWhere(fn ($common) => $common->where('v.store_id', 0)
                ->whereNotExists(fn ($own) => $own->from("{$values} as o")->whereColumn('o.entity_id', 'v.entity_id')
                    ->where('o.attribute_id', $attribute['id'])->where('o.store_id', $storeId))));
    }

    /** @param int[] $categories @return int[] products of these categories, as they are sorted there */
    public function inCategories(array $categories, int $storeId): array
    {
        Cache::make()->tag(...array_map(fn ($id) => "cat_c_p_{$id}", $categories));

        return $this->ids($this->index($storeId)->whereIntegerInRaw('category_id', $categories)->whereIn('visibility', [2, 4])
            ->groupBy('product_id')->orderByRaw('min(position)')->orderByDesc('product_id')->pluck('product_id'));
    }

    /** @param int[] $products @return array<int, int[]> ID => its categories, without the root one */
    public function categoriesOf(array $products, int $storeId): array
    {
        $root = $this->root($storeId);
        $found = [];
        foreach ($this->index($storeId)->whereIntegerInRaw('product_id', $products)->where('category_id', '!=', $root)->orderBy('category_id')->get(['product_id', 'category_id']) as $row) {
            $found[(int) $row->product_id][] = (int) $row->category_id;
        }

        return $found;
    }

    /** @param int[] $categories @return array<int, int> ID => number of products that have a page */
    public function counts(array $categories, int $storeId): array
    {
        return $this->index($storeId)->whereIntegerInRaw('category_id', $categories)->whereIn('visibility', [2, 3, 4])
            ->groupBy('category_id')->selectRaw('category_id, count(*) as products')->pluck('products', 'category_id')->map(fn ($number) => (int) $number)->all();
    }

    private function index(int $storeId): Builder
    {
        $own = "catalog_category_product_index_store{$storeId}";
        $hasOwn = Cache::make()->remember(Cache::CONFIG, "table.{$own}", fn () => $this->db()->getSchemaBuilder()->hasTable($own), ['stores']);

        return $this->table($hasOwn ? $own : 'catalog_category_product_index')->where('store_id', $storeId);
    }

    public function root(int $storeId): int
    {
        return (int) $this->place($storeId)->root_category_id;
    }

    /** The store view with its store and its website */
    public function place(int $storeId): object
    {
        return Cache::make()->once("graphql.place.{$storeId}", fn () => $this->table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->join('store_website as w', 'w.website_id', '=', 's.website_id')->where('s.store_id', $storeId)
            ->first(['s.store_id', 's.code', 's.name', 's.sort_order', 's.group_id', 'g.code as group_code', 'g.name as group_name', 'g.root_category_id',
                'g.default_store_id', 'w.website_id', 'w.code as website_code', 'w.name as website_name', 'w.default_group_id']));
    }

    /**
     * Categories that are on, in the order of their IDs or of the tree
     *
     * @param  array<string, int[]>  $where  ids, parents
     * @return array<int, int> ID => ID of the parent
     */
    public function categories(array $where, int $storeId): array
    {
        $on = Attributes::make()->all('catalog_category')['is_active'];

        return $this->table('catalog_category_entity as e')
            ->when(isset($where['ids']), fn ($one) => $one->whereIntegerInRaw('e.entity_id', $where['ids']))
            ->when(isset($where['parents']), fn ($one) => $one->whereIntegerInRaw('e.parent_id', $where['parents']))
            ->whereIn('e.entity_id', $this->ofAttribute('catalog_category_entity', $on, $storeId)->where('v.value', 1)->select('v.entity_id'))
            ->orderBy('e.position')->orderBy('e.entity_id')
            ->pluck('e.parent_id', 'e.entity_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return int[] */
    private function ids(iterable $ids): array
    {
        return array_values(array_unique(array_map('intval', [...$ids])));
    }
}
