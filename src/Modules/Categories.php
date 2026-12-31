<?php

namespace Laragento\Modules;

use Illuminate\Database\Query\Builder;
use Laragento\Eav\Values;
use Laragento\Events\CatalogFound;
use Laragento\Fields;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CatalogCategoryEntity;
use Laragento\Search\ElasticListing;

/**
 * Everything for the page of a category: Categories::make()->products(4, ['color' => [49], 'price' => [20, 50]], sort: 'price')
 *
 * No search engine is needed: the products, prices and options are read from the database, and the filters are counted for all
 * products of the category. That is good for thousands of products in it; for more, cache the answer or let a search engine
 * (Elasticsearch, OpenSearch, Algolia) find the products and give their IDs to list(): it adds the filters, prices and cards.
 * using(new ElasticListing) takes lists and counts from the index that Magento keeps in Elasticsearch or OpenSearch, and
 * Documents::make()->using(false, forFilters: true) counts from the JSON index of PostgreSQL.
 */
class Categories extends Module
{
    private const PAGE = ['items', 'total', 'page', 'pages', 'filters', 'price', ...self::ON_REQUEST];

    /**
     * Only for who names them in $fields: "steps" is the whole number of a price => how many products cost so much, for ranges of prices;
     * "categories" is the ID of a category => how many of the products are in it; "narrowed" is as "filters", but a chosen filter counts only
     * what is left of the list, without the products that its other options would add
     */
    private const ON_REQUEST = ['steps', 'categories', 'narrowed'];

    private ?ElasticListing $index = null;

    private const VISIBLE_IN_CATALOG = [2, 4];
    private const VISIBLE_IN_SEARCH = [3, 4];

    /** @return array{id: int, name: string, url: ?string, description: ?string, image: ?string, parents: array, children: array}|null */
    public function get(int $id, int|string|null $store = null): ?array
    {
        $storeId = $this->storeId($store);
        Cache::make()->tag("cat_c_{$id}");
        $category = CatalogCategoryEntity::forStore($storeId)->select(['entity_id', 'path'])
            ->selectAttributes(['name', 'is_active', 'description', 'image', 'meta_title', 'meta_description', 'display_mode', 'landing_page'])->find($id);
        $root = $this->root($storeId);
        $path = array_map('intval', explode('/', (string) $category?->path));
        if (! $category || ! $category->is_active || $id === $root || ! in_array($root, $path, true) || ! Catalog::make()->shownCategories([$id], $storeId)) {
            return null;
        }
        $image = $category->image;
        // the categories above and right under this one, with one query for all of them
        $above = array_slice($path, array_search($root, $path, true) + 1, -1);
        $under = $this->under($id);
        Urls::make()->load('category', [$id, ...$above, ...$under], $storeId);
        $names = array_column($this->names([...$above, ...$under], $storeId), null, 'id');

        return [
            'id' => $id,
            'name' => $category->name,
            'url' => Urls::make()->category($id, $storeId),
            'description' => Content::make()->html($category->description, $storeId),
            // new versions keep the whole path, old ones only the name of the file
            'image' => $image ? Urls::make()->media(preg_replace('~^/?(media/)?~', '', str_contains($image, '/') ? $image : "catalog/category/{$image}"), $storeId) : null,
            'meta_title' => $category->meta_title ?: $category->name,
            'meta_description' => $category->meta_description,
            // PRODUCTS, PAGE (only the block and the widgets) or PRODUCTS_AND_PAGE
            'mode' => $category->display_mode ?: 'PRODUCTS',
            // ID of the block, see Content::block()
            'block' => $category->landing_page ? (int) $category->landing_page : null,
            'parents' => array_values(array_intersect_key($names, array_flip($above))),
            'children' => array_values(array_intersect_key($names, array_flip($under))),
        ];
    }

    /**
     * The menu, or with $from only the branch under this category
     *
     * @return array of ['id', 'name', 'url', 'children' => the same]
     */
    public function tree(int|string|null $store = null, ?int $from = null): array
    {
        $storeId = $this->storeId($store);

        // the whole menu is kept, and what is hidden from this customer is taken out after that
        return $this->shown($storeId, Cache::make()->remember(Cache::DATA, "menu.{$storeId}.{$from}", fn () => $this->branch($from ?? $this->root($storeId), $storeId), ['menu']));
    }

    protected function shown(int $storeId, array $tree): array
    {
        $ids = [];
        array_walk_recursive($tree, function ($value, $key) use (&$ids) {
            $key === 'id' && $ids[] = $value;
        });
        $shown = Catalog::make()->shownCategories($ids, $storeId);
        if ($shown === $ids) {
            return $tree;
        }
        $shown = array_flip($shown);
        // a category that is shown under a hidden one goes to its place
        $only = function (array $list) use (&$only, $shown): array {
            $found = [];
            foreach ($list as $one) {
                $under = $only($one['children']);
                array_push($found, ...(isset($shown[$one['id']]) ? [array_replace($one, ['children' => $under])] : $under));
            }

            return $found;
        };

        return $only($tree);
    }

    protected function branch(int $root, int $storeId): array
    {
        $rows = CatalogCategoryEntity::forStore($storeId)->select(['entity_id', 'parent_id', 'position'])
            ->selectAttributes(['name'])
            ->where('path', 'like', $this->table('catalog_category_entity')->where('entity_id', $root)->value('path').'/%')
            ->whereAttribute('is_active', 1)->whereAttribute('include_in_menu', 1)
            ->orderBy('position')->orderBy('entity_id')->get();
        $urls = Urls::make()->many('category', $rows->pluck('entity_id')->all(), $storeId);
        $children = $rows->groupBy('parent_id');
        $branch = function (int $parent) use (&$branch, $children, $urls): array {
            return ($children[$parent] ?? collect())->map(fn ($row) => [
                'id' => $row->entity_id, 'name' => $row->name, 'url' => $urls[$row->entity_id] ?? null, 'children' => $branch($row->entity_id),
            ])->values()->all();
        };

        return $branch($root);
    }

    /** The categories above, from the top one: the breadcrumbs. For the nearest one: Categories::make()->parent($id) */
    public function parents(int $id, int|string|null $store = null): array
    {
        return $this->parentsOf([$id], $store)[$id];
    }

    /** @param int[] $ids @return array<int, array> ID => the same as parents(), for many categories */
    public function parentsOf(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        $root = $this->root($storeId);
        $above = array_fill_keys($ids, []);
        foreach ($this->table('catalog_category_entity')->whereIntegerInRaw('entity_id', $ids)->pluck('path', 'entity_id') as $id => $path) {
            $path = array_map('intval', explode('/', $path));
            $place = array_search($root, $path, true);
            $above[$id] = $place === false ? [] : array_slice($path, $place + 1, -1);
        }

        return $this->withNames($above, $storeId);
    }

    /** @param int[] $ids @return array<int, array> ID => the same as children(), for many categories */
    public function childrenOf(array $ids, int|string|null $store = null): array
    {
        $under = array_fill_keys($ids, []);
        foreach ($this->table('catalog_category_entity')->whereIntegerInRaw('parent_id', $ids)->orderBy('position')->orderBy('entity_id')
            ->get(['entity_id', 'parent_id']) as $row) {
            $under[$row->parent_id][] = (int) $row->entity_id;
        }

        return $this->withNames($under, $this->storeId($store));
    }

    /** @param array<int, int[]> $lists */
    protected function withNames(array $lists, int $storeId): array
    {
        $names = array_column($this->names(array_values(array_unique(array_merge([], ...array_values($lists)))), $storeId), null, 'id');

        return array_map(fn ($ids) => array_values(array_filter(array_map(fn ($id) => $names[$id] ?? null, $ids))), $lists);
    }

    /** @return array{id: int, name: string, url: ?string}|null null for a category of the first level */
    public function parent(int $id, int|string|null $store = null): ?array
    {
        $parents = $this->parents($id, $store);

        return $parents ? end($parents) : null;
    }

    /**
     * The categories right under this one, also those that are not in the menu. The whole branch is in tree().
     *
     * @return array of ['id', 'name', 'url']
     */
    public function children(int $id, int|string|null $store = null): array
    {
        return $this->childrenOf([$id], $store)[$id];
    }

    protected function under(int $id): array
    {
        return $this->table('catalog_category_entity')->where('parent_id', $id)->orderBy('position')->orderBy('entity_id')
            ->pluck('entity_id')->map(fn ($child) => (int) $child)->all();
    }

    /**
     * One page of a category with everything for the filters
     *
     * @param array $filters code of the attribute => ID of the option or several of them (one of them is enough),
     *   'price' => [from, to], where one of them can be null
     * @param string $sort position, name, price, new, or the code of an attribute; '-price' is from the largest
     * @param string|string[]|Fields|null $fields only these: ['items.name', 'items.price', 'total']; without "filters" they are not counted
     * @return array{items: array, total: int, page: int, pages: int, filters: array, price: array}
     */
    public function products(
        int $categoryId, array $filters = [], string $sort = 'position', int $page = 1, int $perPage = 12,
        int $group = 0, int|string|null $store = null, string|array|Fields|null $fields = null
    ): array {
        $this->checkSize($perPage);
        $storeId = $this->storeId($store);
        $found = $this->indexed($this->inIndex($categoryId), $this->placeIn($categoryId),
            $filters, $sort, $page, $perPage, $group, $storeId, $fields);
        if ($found) {
            Cache::make()->tag("cat_c_p_{$categoryId}");

            return $found;
        }

        return $this->inTables($categoryId, $filters, $sort, $page, $perPage, $group, $storeId, $fields);
    }

    private function inTables(int $categoryId, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, string|array|Fields|null $fields): array
    {
        return Cache::make()->batch(fn () => $this->page($this->inCategory($categoryId, $storeId), $filters, $sort, $page, $perPage, $group, $storeId, 'c.position', $fields));
    }

    /**
     * The first products of several categories: productsOfMany([20, 21, 22], perPage: 4). From the search index it is one request for all of them
     *
     * @param int[] $categoryIds
     * @return array<int, array> ID of the category => the same as products() gives
     */
    public function productsOfMany(
        array $categoryIds, array $filters = [], string $sort = 'position', int $page = 1, int $perPage = 12,
        int $group = 0, int|string|null $store = null, string|array|Fields|null $fields = null
    ): array {
        $this->checkSize($perPage);
        $storeId = $this->storeId($store);
        $categoryIds = array_values(array_unique($categoryIds));

        return Cache::make()->batch(function () use ($categoryIds, $filters, $sort, $page, $perPage, $group, $storeId, $fields) {
            $lists = array_combine($categoryIds, array_map(fn (int $id) => [$this->inIndex($id), $this->placeIn($id)], $categoryIds));
            $found = $this->indexedMany($lists, $filters, $sort, $page, $perPage, $group, $storeId, $fields);
            foreach ($found as $id => $one) {
                Cache::make()->tag("cat_c_p_{$id}");
                // the index is not asked again
                $found[$id] = $one ?? $this->inTables($id, $filters, $sort, $page, $perPage, $group, $storeId, $fields);
            }

            return $found;
        });
    }

    /** Lists and the counts of their filters come from this index; null: from the tables */
    public function using(?ElasticListing $index): void
    {
        $this->index = $index;
    }

    protected function inIndex(int $categoryId): array
    {
        return ['bool' => ['filter' => [['term' => ['category_ids' => $categoryId]], ['terms' => ['visibility' => self::VISIBLE_IN_CATALOG]]]]];
    }

    /** The order of the category itself */
    private function placeIn(int $categoryId): array
    {
        return [["position_category_{$categoryId}" => ['order' => 'asc', 'missing' => '_last', 'unmapped_type' => 'long']]];
    }

    /**
     * The same as products(), with the products and the counts from the search engine
     *
     * @param array $query which products, a clause of Elasticsearch
     * @param array<int, array> $position their own order
     * @return array|null null when the index is not used or cannot answer
     */
    public function indexed(
        array $query, array $position, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, string|array|Fields|null $fields = null
    ): ?array {
        return $this->indexedMany([[$query, $position]], $filters, $sort, $page, $perPage, $group, $storeId, $fields)[0];
    }

    /** @param array<int, array{0: array, 1: array}> $lists the query and the position of each @return array<int, array|null> with the same keys */
    protected function indexedMany(
        array $lists, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, string|array|Fields|null $fields
    ): array {
        // the index does not know what is hidden from this customer
        if (! $this->index || $this->isHeard(CatalogFound::class)) {
            return array_map(fn () => null, $lists);
        }
        $fields = Fields::of($fields);
        $fields->check(self::PAGE);
        $attributes = $this->filterable();
        $this->checkFilters($filters, $attributes);
        $all = $this->index->findMany($lists, $attributes, $filters, $sort, max(1, $page), $perPage, $group, $storeId, $fields->needs('filters'), $this->onRequest($fields));

        return Cache::make()->batch(function () use ($all, $fields, $attributes, $filters, $group, $storeId) {
            $ids = $fields->needs('items') ? array_values(array_unique(array_merge([], ...array_column(array_filter($all), 'ids')))) : [];
            $cards = $ids ? array_column(Products::make()->cards($ids, $group, $storeId, $fields->under('items')->plus('id')), null, 'id') : [];

            return array_map(fn (?array $found) => $found ? $fields->pick([
                'items' => array_values(array_intersect_key(array_replace(array_flip($found['ids']), $cards), array_flip($found['ids']), $cards)),
                'total' => $found['total'],
                'page' => $found['page'],
                'pages' => $found['pages'],
                'filters' => $fields->needs('filters') ? $this->facets($attributes, $found['counts'], $filters, $storeId) : [],
                'price' => $found['price'],
            ] + (isset($found['more']['narrowed']) ? ['narrowed' => $this->facets($attributes, $found['more']['narrowed'], $filters, $storeId)] : []) + $found['more']) : null, $all);
        });
    }

    protected function checkFilters(array $filters, array $attributes): void
    {
        if ($unknown = array_diff_key($filters, $attributes, ['price' => 1])) {
            throw new ModuleException('There is no filter "'.array_key_first($unknown).'"');
        }
    }

    protected function inCategory(int $categoryId, int $storeId): Builder
    {
        $index = $this->indexTable($storeId);
        Cache::make()->tag("cat_c_p_{$categoryId}");

        return $this->table("{$index} as c")->join('catalog_product_entity as e', 'e.entity_id', '=', 'c.product_id')
            ->where('c.category_id', $categoryId)->where('c.store_id', $storeId)
            ->whereIn('c.visibility', self::VISIBLE_IN_CATALOG);
    }

    private function indexTable(int $storeId): string
    {
        $index = "catalog_category_product_index_store{$storeId}";
        $hasOwn = Cache::make()->remember(Cache::CONFIG, "table.{$index}", fn () => $this->db()->getSchemaBuilder()->hasTable($index), ['stores']);

        return $hasOwn ? $index : 'catalog_category_product_index';
    }

    /**
     * Only the filters: products() without the cards, for a page that shows them apart
     *
     * @param array $filters what is chosen already, as in products()
     * @return array{total: int, filters: array, price: array}
     */
    public function filters(int $categoryId, array $filters = [], int $group = 0, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        // a page of no products
        $found = $this->indexed($this->inIndex($categoryId), [], $filters, 'position', 1, 0, $group, $storeId, null) ?? Cache::make()->batch(fn () => $this->page($this->inCategory($categoryId, $storeId), $filters, 'position', 1, 0, $group, $storeId, 'c.position'));

        return ['total' => $found['total'], 'filters' => $found['filters'], 'price' => $found['price']];
    }

    /**
     * The same for products that something else has found, for example a search engine: list([5, 3, 8])
     *
     * @param int[] $ids the order is kept with the sort "position"
     * @param int[] $visibility which products may be shown: 2 is the catalog, 3 is the search, 4 is both
     */
    public function list(
        array $ids, array $filters = [], string $sort = 'position', int $page = 1, int $perPage = 12,
        int $group = 0, int|string|null $store = null, string|array|Fields|null $fields = null, array $visibility = self::VISIBLE_IN_SEARCH
    ): array {
        $this->checkSize($perPage);
        $storeId = $this->storeId($store);
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $visible = \Laragento\Models\CatalogProductEntity::forStore($storeId)->withDocuments()->select('entity_id')
            ->whereIntegerInRaw('entity_id', $ids)
            ->whereAttribute('status', 1)->whereAttributeIn('visibility', $visibility)->pluck('entity_id')->all();
        $places = array_flip($ids);
        $order = 'CASE e.entity_id';
        foreach ($visible as $id) {
            $order .= ' WHEN '.(int) $id.' THEN '.$places[$id];
        }
        $query = $this->table('catalog_product_entity as e')->whereIntegerInRaw('e.entity_id', $visible);

        return Cache::make()->batch(fn () => $this->page($query, $filters, $sort, $page, $perPage, $group, $storeId, $visible ? $order.' END' : '1', $fields));
    }

    // inside

    protected function checkSize(int $perPage): void
    {
        if ($perPage < 1 || $perPage > 200) {
            throw new ModuleException('A page has from 1 to 200 products');
        }
    }

    protected function page(
        Builder $query, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, string $position,
        string|array|Fields|null $fields = null
    ): array {
        $fields = Fields::of($fields);
        $fields->check(self::PAGE);
        [$sort, $ties] = $this->ties($sort);
        $onRequest = $this->onRequest($fields);
        $attributes = $this->filterable();
        $this->checkFilters($filters, $attributes);
        $websiteId = $this->websiteId($storeId);
        $query->join('catalog_product_index_price as p', fn ($join) => $join->on('p.entity_id', '=', 'e.entity_id')
            ->where('p.customer_group_id', $group)->where('p.website_id', $websiteId));
        if (! Settings::make()->isOn('cataloginventory/options/show_out_of_stock', $storeId)) {
            Inventory::make()->onlySalable($query, 'e.entity_id', $storeId);
        }
        $rows = $this->sort($query, $sort, $position, $storeId)
            // many products have the same position; without this one could be on two pages and another on none
            ->orderBy('e.entity_id', $ties)->get(['e.entity_id', 'e.type_id', 'p.min_price']);
        $shown = array_flip(Catalog::make()->shown($rows->pluck('entity_id')->map(fn ($id) => (int) $id)->all(), $storeId));
        $rows = $rows->filter(fn ($row) => isset($shown[$row->entity_id]))->values();
        Cache::make()->know('types', $rows->pluck('type_id', 'entity_id')->all());
        $inside = $this->inside($rows, $group, $websiteId);
        $prices = $this->prices($rows, $inside);
        if (ltrim($sort, '-') === 'price') {
            $sort === 'price' ? asort($prices) : arsort($prices);
        }
        // the options of all products of the category are the slowest part, they are only for the filters
        $values = $fields->needs('filters') || in_array('narrowed', $onRequest, true) || array_diff_key($filters, ['price' => 1]) ? $this->values($rows, $inside, $attributes, $storeId) : [];

        // what every filter alone lets through
        $passed = [];
        foreach ($filters as $code => $wanted) {
            if ($code === 'price') {
                [$from, $to] = array_pad(array_values((array) $wanted), 2, null);
                $passed[$code] = array_filter($prices, fn ($price) => (! is_numeric($from) || $price >= $from - 0.0001)
                    && (! is_numeric($to) || $price <= $to + 0.0001));
            } else {
                $wanted = array_flip(array_map('intval', (array) $wanted));
                $passed[$code] = array_filter($prices, fn ($id) => (bool) array_intersect_key($values[$code][$id] ?? [], $wanted), ARRAY_FILTER_USE_KEY);
            }
        }
        // all filters but one: the chosen options of an attribute do not hide its other options
        $without = fn (?string $except) => array_intersect_key($prices, ...array_values(array_diff_key($passed, [$except => 1])));
        $found = $without(null);
        $pages = max(1, (int) ceil(count($found) / max(1, $perPage)));
        $page = max(1, min($page, $pages));
        $range = $without('price');
        $ids = array_slice(array_keys($found), ($page - 1) * $perPage, $perPage);

        return $fields->pick([
            'items' => match (true) {
                ! $fields->needs('items') => [],
                // they are from the database right now, there is nothing more to read
                $fields->under('items')->isOnly('id') => array_map(fn (int $id) => ['id' => $id], $ids),
                default => Products::make()->cards($ids, $group, $storeId, $fields->under('items')),
            },
            'total' => count($found),
            'page' => $page,
            'pages' => $pages,
            'filters' => $fields->needs('filters') ? $this->facets($attributes, $this->counts($values, $filters, $found, $without), $filters, $storeId) : [],
            'price' => ['min' => $range ? min($range) : null, 'max' => $range ? max($range) : null],
        ] + (in_array('narrowed', $onRequest, true) ? ['narrowed' => $this->facets($attributes, $this->counts($values, [], $found, $without), $filters, $storeId)] : [])
            + $this->more($found, $onRequest, $storeId));
    }

    /** @return array{0: string, 1: string} the sort, and the direction of the IDs for products that are equal in it: "position,-id" */
    protected function ties(string $sort): array
    {
        [$sort, $ties] = explode(',', "{$sort},id");

        return [$sort, $ties === '-id' ? 'desc' : 'asc'];
    }

    /** @return string[] */
    private function onRequest(Fields $fields): array
    {
        return $fields->isAll() ? [] : array_values(array_filter(self::ON_REQUEST, fn ($one) => $fields->needs($one)));
    }

    /** @param array<int, float> $found ID => price */
    private function more(array $found, array $wanted, int $storeId): array
    {
        $more = [];
        if (in_array('steps', $wanted, true)) {
            $more['steps'] = array_count_values(array_map(fn ($price) => (int) floor($price), array_filter($found, fn ($price) => $price !== null)));
            ksort($more['steps']);
        }
        if (in_array('categories', $wanted, true)) {
            $more['categories'] = [];
            foreach (array_chunk(array_keys($found), 5000) as $ids) {
                $counts = $this->table($this->indexTable($storeId))->where('store_id', $storeId)->whereIntegerInRaw('product_id', $ids)
                    ->groupBy('category_id')->selectRaw('category_id, count(*) as products')->pluck('products', 'category_id');
                foreach ($counts as $id => $products) {
                    $more['categories'][(int) $id] = ($more['categories'][(int) $id] ?? 0) + (int) $products;
                }
            }
        }

        return $more;
    }

    /** @return array code => ['id', 'table' => int, varchar or text, 'is_yes_no'], attributes with "Use in Layered Navigation" */
    public function filterable(): array
    {
        return Cache::make()->remember(Cache::DATA, 'filters', fn () => $this->table('catalog_eav_attribute as c')
            ->join('eav_attribute as a', 'a.attribute_id', '=', 'c.attribute_id')
            ->where('c.is_filterable', '>', 0)->whereIn('a.frontend_input', ['select', 'multiselect', 'boolean'])
            ->whereIn('a.backend_type', ['int', 'varchar', 'text'])
            ->orderBy('c.position')->orderBy('a.attribute_id')
            ->get(['a.attribute_id', 'a.attribute_code', 'a.backend_type', 'a.frontend_input'])->mapWithKeys(fn ($row) => [$row->attribute_code => [
                'id' => (int) $row->attribute_id, 'table' => $row->backend_type, 'is_yes_no' => $row->frontend_input === 'boolean',
            ]])->all(), ['eav']);
    }

    /**
     * What is inside the configurable products of the list, with one query for the prices and for the filters
     *
     * @return object[] with parent, child, type_id, is_here (is it on this website) and price, null when it is not in the index
     */
    protected function inside(\Illuminate\Support\Collection $rows, int $group, int $websiteId): array
    {
        $inside = [];
        foreach ($rows->where('type_id', 'configurable')->pluck('entity_id')->chunk(5000) as $ids) {
            array_push($inside, ...$this->table('catalog_product_super_link as l')
                ->join('catalog_product_entity as e', 'e.entity_id', '=', 'l.product_id')
                ->leftJoin('catalog_product_website as w', fn ($join) => $join->on('w.product_id', '=', 'l.product_id')->where('w.website_id', $websiteId))
                ->leftJoin('catalog_product_index_price as c', fn ($join) => $join->on('c.entity_id', '=', 'l.product_id')
                    ->where('c.customer_group_id', $group)->where('c.website_id', $websiteId))
                ->whereIntegerInRaw('l.parent_id', $ids)->orderBy('l.link_id')
                ->get(['l.parent_id as parent', 'l.product_id as child', 'e.type_id', 'w.website_id as is_here', 'c.final_price as price'])->all());
        }

        return $inside;
    }

    /** @return array<int, float> ID => price, in the order of the rows */
    protected function prices(\Illuminate\Support\Collection $rows, array $inside): array
    {
        // "min_price" of a configurable product can be old after a change of a price rule; the prices of its products are right
        $cheapest = [];
        foreach ($inside as $one) {
            if ($one->price !== null) {
                $cheapest[$one->parent] = min($cheapest[$one->parent] ?? INF, (float) $one->price);
            }
        }
        $prices = [];
        foreach ($rows as $row) {
            $prices[(int) $row->entity_id] = $cheapest[$row->entity_id] ?? (float) $row->min_price;
        }

        return $prices;
    }

    /**
     * Options of the products and of what is inside the configurable ones. They are read from the values themselves: the
     * attribute index of Magento can be switched off, and it does not have the colors and sizes of configurable products.
     *
     * @param  object[]  $inside  see inside()
     * @return array code => [ID of the product => [ID of the option => true]]
     */
    protected function values(\Illuminate\Support\Collection $rows, array $inside, array $attributes, int $storeId): array
    {
        $everything = $inside;
        $inside = array_filter($inside, fn ($one) => $one->is_here !== null);
        $own = $rows->pluck('entity_id')->map(fn ($id) => (int) $id)->flip()->all();
        $fromDocuments = $this->valuesOfDocuments($own, $everything, $attributes, $storeId);
        if ($fromDocuments !== null) {
            return $fromDocuments;
        }
        // the status comes with the options: a query for it alone would read the same table once more
        $found = [];
        foreach (array_chunk(array_keys($own + array_column($inside, 'child', 'child')), 5000) as $ids) {
            $found += Values::read(new CatalogProductEntity(), $ids, [...array_keys($attributes), 'status'], $storeId);
        }
        $children = array_fill_keys($rows->where('type_id', 'configurable')->pluck('entity_id')->all(), null);
        foreach ($inside as $one) {
            if ($found[$one->child]['status'] === 1) {
                $children[$one->parent][] = (int) $one->child;
            }
        }
        Cache::make()->know('types', array_column($inside, 'type_id', 'child'));
        // the cards of these products do not ask for it again
        Cache::make()->know("children.configurable.{$storeId}", $children);
        $parents = [];
        foreach (Catalog::make()->children(array_keys($children), 'configurable', $storeId) as $parent => $shown) {
            foreach ($shown as $child) {
                $parents[$child][] = $parent;
            }
        }
        $values = [];
        foreach (array_keys($own + $parents) as $id) {
            foreach (array_intersect_key($found[$id], $attributes) as $code => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $options = array_fill_keys(array_map('intval', explode(',', (string) $value)), true);
                foreach (array_merge(isset($own[$id]) ? [$id] : [], $parents[$id] ?? []) as $product) {
                    $values[$code][$product] = ($values[$code][$product] ?? []) + $options;
                }
            }
        }

        return $values;
    }

    /**
     * The same from the JSON index of PostgreSQL: every variant has a document, and its options are added to the main product here
     *
     * @param  array<int, mixed>  $own  the products of the list as keys
     * @param  object[]  $inside  see inside(), also what is not on this website
     * @return array|null null when the index is not used
     */
    protected function valuesOfDocuments(array $own, array $inside, array $attributes, int $storeId): ?array
    {
        $parents = [];
        foreach ($inside as $one) {
            if ($one->is_here !== null) {
                $parents[(int) $one->child][] = (int) $one->parent;
            }
        }
        // somebody may hide some of the variants
        $parents = array_intersect_key($parents, array_flip(Catalog::make()->shown(array_keys($parents), $storeId)));
        // the row of a main product has all its enabled variants, so it is right only when each of them is here and shown
        $partial = [];
        foreach ($inside as $one) {
            if ($one->is_here === null || ! isset($parents[$one->child])) {
                $partial[$one->parent] = true;
            }
        }
        $codes = array_keys($attributes);
        $merged = Documents::make()->merged(array_keys(array_diff_key($own, $partial)), $codes, $storeId);
        $rest = array_diff_key($own, $merged);
        $variants = $merged ? array_filter(array_map(fn ($mains) => array_values(array_filter($mains, fn ($id) => isset($rest[$id]))), $parents)) : $parents;
        $rows = $rest ? Documents::make()->options(array_keys($rest + $variants), $codes, $storeId) : [];
        if ($rows === null) {
            return null;
        }
        // a change of a color or a size changes the list
        Cache::make()->tag(...array_map(fn ($id) => "cat_p_{$id}", array_keys($parents)));
        $names = [];
        foreach ($codes as $place => $code) {
            $names["o{$place}"] = $code;
        }
        // the variants of a product differ in few options, so every text is split once
        $values = $split = [];
        $enabled = [];
        foreach ($merged as $id => $row) {
            foreach (array_intersect_key($row['options'], $attributes) as $code => $list) {
                $values[$code][$id] = array_fill_keys($list, true);
            }
            $enabled += array_flip($row['variants']);
        }
        foreach ($rows as $row) {
            $products = $row->status === '1' ? $variants[$row->id] ?? [] : [];
            if ($products) {
                $enabled[$row->id] = true;
            }
            if (isset($rest[$row->id])) {
                $products[] = $row->id;
            }
            if (! $products) {
                continue;
            }
            foreach ($names as $name => $code) {
                $text = $row->$name;
                if ($text === null || $text === '') {
                    continue;
                }
                $options = $split[$text] ??= array_fill_keys(array_map('intval', explode(',', $text)), true);
                foreach ($products as $product) {
                    $values[$code][$product] = isset($values[$code][$product]) ? $values[$code][$product] + $options : $options;
                }
            }
        }

        // the cards of these products do not ask for their variants again
        $children = array_fill_keys(array_unique(array_column($inside, 'parent')), null);
        foreach ($inside as $one) {
            if ($one->is_here !== null && isset($enabled[$one->child])) {
                $children[$one->parent][] = (int) $one->child;
            }
        }
        Cache::make()->know('types', array_column($inside, 'type_id', 'child'));
        Cache::make()->know("children.configurable.{$storeId}", $children);

        // in the order of the filters
        return array_replace(array_intersect_key($attributes, $values), $values);
    }

    /**
     * How many products every option would give
     *
     * @return array of ['code', 'label', 'options' => ['id', 'label', 'count', 'is_chosen', 'swatch']]
     */
    /** @return array code => [option => number of products] */
    protected function counts(array $values, array $filters, array $found, \Closure $without): array
    {
        $counts = [];
        foreach ($values as $code => $products) {
            foreach (array_intersect_key($products, isset($filters[$code]) ? $without($code) : $found) as $options) {
                foreach ($options as $option => $true) {
                    $counts[$code][$option] = ($counts[$code][$option] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /** @param array $counts code => [option => number of products] */
    protected function facets(array $attributes, array $counts, array $filters, int $storeId): array
    {
        // the values of a yes/no are not options
        $optionIds = array_merge([], ...array_map('array_keys', array_values(array_diff_key($counts, array_filter($attributes, fn ($one) => $one['is_yes_no'])))));
        Products::make()->keepOptions(array_column($attributes, 'id'), $storeId);
        $options = Products::make()->optionLabels($optionIds, $storeId);
        $order = Products::make()->optionOrder($optionIds, $storeId);
        $swatches = Products::make()->swatchesOf($optionIds, $storeId);
        $labels = Products::make()->attributeLabels(array_column($attributes, 'id'), $storeId);
        $facets = [];
        foreach ($attributes as $code => ['id' => $id, 'is_yes_no' => $isYesNo]) {
            $list = [];
            foreach ($counts[$code] ?? [] as $value => $products) {
                $label = $isYesNo ? ($value ? 'Yes' : 'No') : $options[$value] ?? null;
                if ($label !== null) {
                    $list[] = [
                        'id' => $value, 'label' => $label, 'count' => $products,
                        'is_chosen' => in_array($value, array_map('intval', (array) ($filters[$code] ?? [])), true),
                        'swatch' => $isYesNo ? null : $swatches[$value] ?? null,
                    ];
                }
            }
            if ($list) {
                // options with the same place are sorted by their names, as in Magento
                usort($list, fn ($a, $b) => [$order[$a['id']] ?? 0, $a['label'], $a['id']] <=> [$order[$b['id']] ?? 0, $b['label'], $b['id']]);
                $facets[] = ['code' => $code, 'label' => $labels[$id] ?? $code, 'options' => $list];
            }
        }

        return $facets;
    }

    protected function sort(Builder $query, string $sort, string $position, int $storeId): Builder
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $sort = ltrim($sort, '-');
        if (in_array($sort, ['position', 'price', 'new'], true)) {
            return match ($sort) {
                'position' => $query->orderByRaw("{$position} {$direction}"),
                // the real prices are known later
                'price' => $query,
                // the newest is first
                'new' => $query->orderBy('e.created_at', $direction === 'asc' ? 'desc' : 'asc'),
            };
        }
        $attribute = $this->table('eav_attribute as a')->join('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where('a.attribute_code', $sort)->where('c.used_for_sort_by', 1)
            ->whereIn('a.backend_type', ['varchar', 'int', 'decimal', 'datetime'])->first(['a.attribute_id', 'a.backend_type'])
            ?? throw new ModuleException("The products cannot be sorted by \"{$sort}\"");

        return $query->orderBy(fn ($value) => $value->from("catalog_product_entity_{$attribute->backend_type} as v")
            ->whereColumn('v.entity_id', 'e.entity_id')->where('v.attribute_id', $attribute->attribute_id)
            ->whereIn('v.store_id', [0, $storeId])->orderByDesc('v.store_id')->limit(1)->select('v.value'), $direction);
    }

    protected function root(int $storeId): int
    {
        return (int) Cache::make()->remember(Cache::CONFIG, "root.{$storeId}", fn () => $this->table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->where('s.store_id', $storeId)->value('g.root_category_id'), ['stores'], fn () => Settings::make()->version());
    }

    protected function names(array $ids, int $storeId): array
    {
        $ids = Catalog::make()->shownCategories($ids, $storeId);
        $names = CatalogCategoryEntity::forStore($storeId)->select('entity_id')->selectAttributes(['name'])
            ->whereIntegerInRaw('entity_id', $ids)->whereAttribute('is_active', 1)->pluck('name', 'entity_id');
        $urls = Urls::make()->many('category', $ids, $storeId);

        return array_values(array_map(
            fn ($id) => ['id' => $id, 'name' => $names[$id], 'url' => $urls[$id] ?? null],
            array_filter($ids, fn ($id) => isset($names[$id]))
        ));
    }

}
