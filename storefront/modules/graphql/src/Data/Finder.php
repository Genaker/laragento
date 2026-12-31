<?php

namespace Laragento\GraphQl\Data;

use Illuminate\Database\Query\Builder;
use Laragento\Models\Quote;
use Laragento\Modules\Cache;
use Laragento\Modules\Module;
use Laragento\Modules\Settings;
use Laragento\Modules\Urls;

/** What the questions of GraphQL need from the database and the other modules do not have */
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

    /** @param int[] $ids @return array<int, array> product => list of ['id', 'file', 'label', 'video', 'position'], without the hidden ones */
    public function media(array $ids, int $storeId): array
    {
        $rows = $this->table('catalog_product_entity_media_gallery_value_to_entity as e')->join('catalog_product_entity_media_gallery as g', 'g.value_id', '=', 'e.value_id')
            ->leftJoin('catalog_product_entity_media_gallery_value as v', fn ($join) => $join->on('v.value_id', '=', 'g.value_id')->on('v.entity_id', '=', 'e.entity_id')
                ->whereIntegerInRaw('v.store_id', [0, $storeId]))
            ->whereIntegerInRaw('e.entity_id', $ids)->where('g.disabled', 0)->orderBy('v.store_id')
            ->get(['e.entity_id', 'g.value_id', 'g.value', 'g.media_type', 'v.label', 'v.position', 'v.disabled']);
        $videos = [];
        $withVideo = $rows->where('media_type', '!=', 'image')->pluck('value_id')->unique();
        foreach ($withVideo->isEmpty() ? [] : $this->table('catalog_product_entity_media_gallery_value_video')->whereIntegerInRaw('value_id', $withVideo)
            ->whereIn('store_id', [0, $storeId])->orderBy('store_id')->get() as $video) {
            $videos[$video->value_id] = [
                'media_type' => 'external-video', 'video_provider' => (string) $video->provider, 'video_url' => $video->url, 'video_title' => $video->title,
                'video_description' => $video->description, 'video_metadata' => $video->metadata,
            ];
        }
        $found = [];
        foreach ($rows as $row) {
            $old = $found[$row->entity_id][$row->value_id] ?? ['label' => null, 'position' => 0, 'is_hidden' => 0];
            $found[$row->entity_id][$row->value_id] = [
                'id' => (int) $row->value_id, 'file' => $row->value, 'media_type' => $row->media_type, 'video' => $videos[$row->value_id] ?? null,
                // an empty field of the store is taken from the row of all stores
                'label' => $row->label ?? $old['label'], 'position' => (int) ($row->position ?? $old['position']), 'is_hidden' => $row->disabled ?? $old['is_hidden'],
            ];
        }

        return array_map(function (array $pictures) {
            $pictures = array_filter($pictures, fn ($one) => ! $one['is_hidden']);
            usort($pictures, fn ($a, $b) => [$a['position'], $a['id']] <=> [$b['position'], $b['id']]);

            return $pictures;
        }, $found);
    }

    /** The picture of products without a picture, when the shop has one */
    public function placeholder(int $storeId): ?string
    {
        $file = Settings::make()->get('catalog/placeholder/image_placeholder', null, $storeId);

        return $file ? Urls::make()->media("catalog/product/placeholder/{$file}", $storeId) : null;
    }

    /**
     * What is chosen in configurable products, in the order of the admin panel
     *
     * @param  int[]  $ids
     * @return array<int, array> ID => list of ['id', 'attribute', 'code', 'position', 'use_default']
     */
    public function superAttributes(array $ids): array
    {
        $found = [];
        foreach ($this->table('catalog_product_super_attribute as s')->join('eav_attribute as a', 'a.attribute_id', '=', 's.attribute_id')
            ->leftJoin('catalog_product_super_attribute_label as l', fn ($join) => $join->on('l.product_super_attribute_id', '=', 's.product_super_attribute_id')->where('l.store_id', 0))
            ->whereIntegerInRaw('s.product_id', $ids)->orderBy('s.position')->orderBy('s.product_super_attribute_id')
            ->get(['s.product_super_attribute_id', 's.product_id', 's.attribute_id', 's.position', 'a.attribute_code', 'l.use_default']) as $row) {
            $found[(int) $row->product_id][] = [
                'id' => (int) $row->product_super_attribute_id, 'attribute' => (int) $row->attribute_id, 'code' => $row->attribute_code,
                'position' => (int) $row->position, 'use_default' => (bool) $row->use_default,
            ];
        }

        return $found;
    }

    /** @param int[] $ids @return array<int, array> grouped product => list of ['id', 'qty', 'position'] */
    public function grouped(array $ids): array
    {
        $attribute = fn (string $code) => $this->table('catalog_product_link_attribute')->where('link_type_id', 3)->where('product_link_attribute_code', $code)->select('product_link_attribute_id');
        $found = [];
        foreach ($this->table('catalog_product_link as l')
            ->leftJoin('catalog_product_link_attribute_decimal as q', fn ($join) => $join->on('q.link_id', '=', 'l.link_id')->whereIn('q.product_link_attribute_id', $attribute('qty')))
            ->leftJoin('catalog_product_link_attribute_int as p', fn ($join) => $join->on('p.link_id', '=', 'l.link_id')->whereIn('p.product_link_attribute_id', $attribute('position')))
            ->whereIntegerInRaw('l.product_id', $ids)->where('l.link_type_id', 3)->orderByRaw('coalesce(p.value, 0)')->orderBy('l.link_id')
            ->get(['l.product_id', 'l.linked_product_id', 'q.value as qty', 'p.value as position']) as $row) {
            $found[(int) $row->product_id][] = ['id' => (int) $row->linked_product_id, 'qty' => (float) $row->qty, 'position' => (int) $row->position];
        }

        return $found;
    }

    /** @param int[] $ids @return array<int, array> bundle => its parts, each with the products to choose from */
    public function bundled(array $ids, int $storeId): array
    {
        $options = [];
        foreach ($this->table('catalog_product_bundle_selection as s')->join('catalog_product_entity as e', 'e.entity_id', '=', 's.product_id')
            ->whereIntegerInRaw('s.parent_product_id', $ids)->orderBy('s.position')->orderBy('s.selection_id')->get(['s.*']) as $row) {
            $options[(int) $row->option_id][] = [
                'id' => (int) $row->selection_id, 'product' => (int) $row->product_id, 'position' => (int) $row->position, 'is_default' => (bool) $row->is_default,
                'price' => (float) $row->selection_price_value, 'price_type' => $row->selection_price_type ? 'PERCENT' : 'FIXED',
                'quantity' => (float) $row->selection_qty, 'can_change_quantity' => (bool) $row->selection_can_change_qty,
            ];
        }
        $title = fn (int $store) => $this->table('catalog_product_bundle_option_value as v')->whereColumn('v.option_id', 'o.option_id')
            ->whereColumn('v.parent_product_id', 'o.parent_id')->where('v.store_id', $store)->limit(1)->select('v.title');
        $found = [];
        foreach ($this->table('catalog_product_bundle_option as o')->whereIntegerInRaw('o.parent_id', $ids)->orderBy('o.position')->orderBy('o.option_id')
            ->select('o.*')->selectSub($title($storeId), 'own_title')->selectSub($title(0), 'title')->get() as $row) {
            $found[(int) $row->parent_id][] = [
                'option_id' => (int) $row->option_id, 'title' => $row->own_title ?? $row->title, 'required' => (bool) $row->required, 'type' => $row->type,
                'position' => (int) $row->position, 'options' => $options[(int) $row->option_id] ?? [],
            ];
        }

        return $found;
    }

    /**
     * @param  string  $type  link: what is sold, or sample: what everybody can have
     * @param  int[]  $ids
     * @return array<int, array> product => list of ['id', 'title', 'sort_order', 'price', 'has_sample']
     */
    public function downloads(string $type, array $ids, int $storeId): array
    {
        $id = "{$type}_id";
        $website = $this->place($storeId)->website_id;
        $of = fn (string $table, string $scope, int $value, string $column) => $this->table("downloadable_{$type}_{$table} as v")
            ->whereColumn("v.{$id}", "d.{$id}")->where("v.{$scope}", $value)->limit(1)->select("v.{$column}");
        $query = $this->table("downloadable_{$type} as d")->whereIntegerInRaw('d.product_id', $ids)->orderBy('d.sort_order')->orderBy("d.{$id}")->select('d.*')
            ->selectSub($of('title', 'store_id', $storeId, 'title'), 'own_title')->selectSub($of('title', 'store_id', 0, 'title'), 'title');
        if ($type === 'link') {
            $query->selectSub($of('price', 'website_id', $website, 'price'), 'own_price')->selectSub($of('price', 'website_id', 0, 'price'), 'price');
        }
        $found = [];
        foreach ($query->get() as $row) {
            $found[(int) $row->product_id][] = [
                'id' => (int) $row->$id, 'title' => $row->own_title ?? $row->title, 'sort_order' => (int) $row->sort_order,
                'price' => (float) ($row->own_price ?? $row->price ?? 0), 'has_sample' => (string) $row->sample_url !== '' || (string) $row->sample_file !== '',
            ];
        }

        return $found;
    }

    /** @param int[] $bundles @return array<int, float> what the dearest choice costs */
    public function dearest(array $bundles, int $group, int $storeId): array
    {
        return $bundles ? $this->table('catalog_product_index_price')->whereIntegerInRaw('entity_id', $bundles)->where('customer_group_id', $group)
            ->where('website_id', $this->place($storeId)->website_id)->pluck('max_price', 'entity_id')->map(fn ($price) => (float) $price)->all() : [];
    }

    /** @param int[] $ids @return array<int, array> product => list of ['qty', 'price', 'percent'], the lowest one of each quantity */
    public function tiers(array $ids, int $group, int $storeId): array
    {
        $found = [];
        foreach ($this->table('catalog_product_entity_tier_price')->whereIntegerInRaw('entity_id', $ids)->whereIn('website_id', [0, $this->websiteId($storeId)])
            ->where(fn ($any) => $any->where('all_groups', 1)->orWhere('customer_group_id', $group))->orderBy('qty')->orderBy('value_id')
            ->get(['entity_id', 'qty', 'value', 'percentage_value']) as $row) {
            $found[(int) $row->entity_id][] = ['qty' => (float) $row->qty, 'price' => (float) $row->value, 'percent' => $row->percentage_value === null ? null : (float) $row->percentage_value];
        }

        return $found;
    }

    /** @param int[] $products @return array{options: array<int, object>, values: array<int, int>} what Options does not have: the order, and the limits of files */
    public function optionDetails(array $products): array
    {
        $options = $this->table('catalog_product_option')->whereIntegerInRaw('product_id', $products)
            ->get(['option_id', 'sort_order', 'file_extension', 'image_size_x', 'image_size_y'])->keyBy('option_id')->all();

        return ['options' => $options, 'values' => $options ? $this->table('catalog_product_option_type_value')->whereIntegerInRaw('option_id', array_keys($options))
            ->pluck('sort_order', 'option_type_id')->map(fn ($order) => (int) $order)->all() : []];
    }

    /** @return object[] the lines of a cart, with "variant" (the product inside) and "choice" (attribute => option) */
    public function cartLines(int $cart): array
    {
        $rows = $this->table('quote_item')->where('quote_id', $cart)->orderBy('item_id')->get();
        $chosen = [];
        foreach ($this->table('quote_item_option')->whereIntegerInRaw('item_id', $rows->pluck('item_id')->all())
            ->whereIn('code', ['attributes', 'selection_id', 'bundle_selection_attributes', 'downloadable_link_ids'])->get(['item_id', 'code', 'value']) as $one) {
            $chosen[$one->item_id][$one->code] = $one->value;
        }
        $inside = $rows->whereNotNull('parent_item_id')->groupBy('parent_item_id');

        return $rows->whereNull('parent_item_id')->map(function ($row) use ($chosen, $inside) {
            $own = $chosen[$row->item_id] ?? [];
            $parts = $inside[$row->item_id] ?? collect();
            $row->variant = $row->product_type === 'configurable' && $parts->isNotEmpty() ? (int) $parts->first()->product_id : null;
            $row->choice = json_decode($own['attributes'] ?? '', true) ?: [];
            $row->links = array_map('intval', array_filter(explode(',', $own['downloadable_link_ids'] ?? '')));
            // what is in the bundle, with its price: Magento keeps both with the part
            $row->parts = $row->product_type === 'bundle' ? $parts->map(fn ($part) => ['selection' => (int) ($chosen[$part->item_id]['selection_id'] ?? 0), 'name' => $part->name]
                + (json_decode($chosen[$part->item_id]['bundle_selection_attributes'] ?? '', true) ?: []))->values()->all() : [];

            return $row;
        })->values()->all();
    }

    /** @return array|null what Magento has counted for a cart with a bundle, as Checkout::totals(); null when there is no bundle */
    public function bundleSums(Quote $cart): ?array
    {
        if (! $this->table('quote_item')->where('quote_id', $cart->entity_id)->where('product_type', 'bundle')->exists()) {
            return null;
        }
        $rows = $this->table('quote_address')->where('quote_id', $cart->entity_id)->get();
        $sum = fn (string $column) => (float) $rows->sum(fn ($row) => (float) $row->$column);

        return ['discount_labels' => array_filter($rows->pluck('discount_description')->all()), 'currency' => [
            'subtotal' => (float) $cart->subtotal, 'subtotal_with_tax' => $sum('subtotal_incl_tax') ?: (float) $cart->subtotal, 'discount' => abs($sum('discount_amount')),
            'shipping' => $sum('shipping_amount'), 'shipping_with_tax' => $sum('shipping_incl_tax'), 'tax' => $sum('tax_amount'), 'total' => (float) $cart->grand_total,
        ]];
    }

    /** @return array<int, array<int, int>> line of a cart => [ID of the option of the product => ID of the row] */
    public function cartOptionRows(array $lines): array
    {
        $found = [];
        foreach ($this->table('quote_item_option')->whereIntegerInRaw('item_id', $lines)->where('code', 'like', 'option%')->get(['option_id', 'item_id', 'code']) as $row) {
            $found[(int) $row->item_id][(int) substr($row->code, strlen('option_'))] = (int) $row->option_id;
        }

        return $found;
    }

    /** @return array<int, array<int, int>> rating => [ID of the option => stars] */
    public function stars(): array
    {
        $found = [];
        foreach ($this->table('rating_option')->orderBy('position')->orderBy('option_id')->get(['option_id', 'rating_id', 'value']) as $row) {
            $found[(int) $row->rating_id][(int) $row->option_id] = (int) $row->value;
        }

        return $found;
    }

    /** @param string $type page or block. A text is the identifier */
    public function cms(string $type, int|string $id, int $storeId): ?object
    {
        return $this->table("cms_{$type} as c")->join("cms_{$type}_store as s", "s.{$type}_id", '=', "c.{$type}_id")
            ->where(is_int($id) ? "c.{$type}_id" : 'c.identifier', $id)->where('c.is_active', 1)->whereIn('s.store_id', [0, $storeId])
            ->orderByDesc('s.store_id')->select('c.*')->first();
    }

    /** @param array<int|string> $names IDs or identifiers @return array<int|string, object> only these that are there and are on */
    public function blocks(array $names, int $storeId): array
    {
        $ids = array_filter($names, 'is_int');
        $rows = $this->table('cms_block as c')->join('cms_block_store as s', 's.block_id', '=', 'c.block_id')->where('c.is_active', 1)->whereIn('s.store_id', [0, $storeId])
            ->where(fn (Builder $any) => $any->whereIntegerInRaw('c.block_id', $ids)->orWhereIn('c.identifier', array_map('strval', array_diff_key($names, $ids))))
            // the one of the store comes later and wins
            ->orderBy('s.store_id')->get('c.*');
        $found = $rows->keyBy('block_id')->all() + $rows->keyBy('identifier')->all();

        return array_intersect_key($found, array_flip($names));
    }

    /** @return array{type: string, id: int, path: string, code: int}|null where this address leads, after all its redirects */
    public function address(string $path, int $storeId): ?array
    {
        $code = 0;
        $row = $this->rewrite('request_path', $path, $storeId) ?? $this->rewrite('target_path', $path, $storeId);
        // a circle of redirects must have an end
        for ($step = 0; $row && $row->redirect_type && $step < 10; $step++) {
            $code = $code ?: (int) $row->redirect_type;
            $next = $this->rewrite('request_path', $row->target_path, $storeId) ?? $this->rewrite('target_path', $row->target_path, $storeId);
            if (! $next || $next->url_rewrite_id === $row->url_rewrite_id) {
                break;
            }
            $row = $next;
        }
        if (! $row || ! in_array($row->entity_type, ['product', 'category', 'cms-page'], true)) {
            return null;
        }

        return ['type' => $row->entity_type, 'id' => (int) $row->entity_id, 'path' => $row->request_path, 'code' => $code];
    }

    private function rewrite(string $column, string $path, int $storeId): ?object
    {
        return $this->table('url_rewrite')->where('store_id', $storeId)->where($column, $path)->orderBy('redirect_type')->orderBy('url_rewrite_id')->first();
    }

    /** @param int[] $products @return array<int, array> product => its addresses, with the category when it is in the address */
    public function rewrites(array $products, int $storeId): array
    {
        $found = [];
        foreach ($this->table('url_rewrite')->where('entity_type', 'product')->whereIntegerInRaw('entity_id', $products)->where('store_id', $storeId)
            ->where('redirect_type', 0)->orderBy('url_rewrite_id')->get(['entity_id', 'request_path', 'target_path']) as $row) {
            // catalog/product/view/id/5/category/12
            $parts = array_chunk(array_slice(explode('/', trim($row->target_path, '/')), 3), 2);
            $found[(int) $row->entity_id][] = [
                'url' => $row->request_path, 'parameters' => array_map(fn ($part) => ['name' => $part[0], 'value' => $part[1]], array_filter($parts, fn ($part) => count($part) === 2)),
            ];
        }

        return $found;
    }

    /** @return array<string, array{name: ?string, code: string, iso3: ?string}> */
    public function countries(): array
    {
        return $this->table('directory_country')->orderBy('country_id')->pluck('iso3_code', 'country_id')->all();
    }

    /** @return array<int, string> ID of a region => its code */
    public function regionCodes(): array
    {
        return $this->table('directory_country_region')->pluck('code', 'region_id')->all();
    }

    /** @return int[] */
    private function ids(iterable $ids): array
    {
        return array_values(array_unique(array_map('intval', [...$ids])));
    }
}
