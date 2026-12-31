<?php

namespace Laragento\Modules;

use Illuminate\Support\Collection;
use Laragento\Events\CatalogFound;
use Laragento\Fields;
use Laragento\Eav\Values;
use Laragento\Media\Gallery;
use Laragento\Models\CatalogProductEntity;

/**
 * Everything for the page of a product. Every part is an array that is ready for JSON, so the page can load first and the
 * rest later:
 *
 * Products::make()->get('MH01')             name, price, description, picture
 * Products::make()->configurations('MH01')  sizes and colors with their prices, stock and pictures
 * Products::make()->swatches('MH01')        colors and pictures of the options
 * Products::make()->gallery('MH01')         all pictures and videos
 * Options::make()->of('MH01')               an engraving, a gift wrapping and other customizable options
 * Products::make()->related('MH01')         other products, also upsell() and crosssell()
 * Products::make()->full('MH01')            all of them together
 * Products::make()->get('MH01', fields: ['price'])   nothing but the price
 */
class Products extends Module
{
    private const LINKS = ['related' => 1, 'upsell' => 4, 'crosssell' => 5];

    /** What can be added to a product: the names of the methods and of the keys */
    public const CARD = ['id', 'sku', 'type', 'name', 'url', 'image', 'second_image', 'price', 'is_from', 'old_price', 'in_stock', 'must_choose', 'rating', 'reviews'];

    /** What is never kept with a product */
    private const MONEY = ['price', 'is_from', 'old_price', 'in_stock'];

    private const TEXTS = ['description', 'short_description', 'meta_title', 'meta_description'];

    public const PARTS = ['gallery', 'configurations', 'swatches', 'attributes', 'options', 'related', 'upsell', 'crosssell', 'grouped'];

    private ?\Closure $keeps = null;

    /**
     * The main part of the page; null when a visitor cannot open it: switched off, hidden or of another website
     *
     * @param string[] $with what to add, see PARTS: Products::make()->get('MH01', with: ['gallery', 'related'])
     * @param string|string[]|Fields|null $fields only these, also from PARTS: Products::make()->get('MH01', fields: ['name', 'price', 'gallery.image']).
     *   and what is in $with. The rest is not read from the database
     */
    public function get(
        int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null, array $with = [], string|array|Fields|null $fields = null
    ): ?array {
        $storeId = $this->storeId($store);
        $this->checkParts($with);
        $fields = Fields::of($fields);
        if (! $fields->isAll()) {
            $fields->check([...self::CARD, ...self::TEXTS, 'tiers', ...self::PARTS]);
            $fields = $fields->plus(...$with);
            $with = array_values(array_filter(self::PARTS, fn ($part) => $fields->needs($part)));
        }
        try {
            // main() finds out whether an ID exists
            $id = is_int($product) ? $product : $this->productId($product);
        } catch (ModuleException) {
            return null;
        }

        $read = fn (array $with) => Cache::make()->batch(function () use ($id, $group, $storeId, $with, $fields) {
            if ($fields->isAll() && array_intersect(array_keys(self::LINKS), $with)) {
                $this->prepare($id, $group, $storeId);
            }
            $main = $this->main($id, $group, $storeId, $fields);

            return $fields->pick($main && $with ? $this->load([$main], $with, $group, $storeId)[0] : $main);
        });
        if (! $fields->isAll() || ! $this->keeps || ! ($this->keeps)()) {
            return $read($with);
        }
        // the products it leads to are not kept in it: their cards are the entries that the lists of categories use too
        $links = array_values(array_intersect($with, array_keys(self::LINKS)));
        $own = array_values(array_diff($with, $links));
        // a customer from whom some of its products are hidden has another entry
        $kept = Cache::make()->remember(Cache::DATA, "product.{$id}.{$storeId}.{$group}.".implode(',', $own).'.'.$this->hidden($id, $storeId), fn () => $read($own), [],
            fn () => $this->version($id, $storeId));
        if (! $kept) {
            return null;
        }

        return Cache::make()->batch(function () use ($kept, $id, $links, $group, $storeId) {
            Cache::make()->know('types', [$id => $kept['type']]);
            if ($links) {
                // the prices and the stock of all products of the page are asked for together
                $all = [$id, ...array_merge([], ...array_values($this->linkedIds([$id])[$id] ?? []))];
                $this->prices($all, $group, $storeId);
                Stock::make()->sellable([...$all, ...array_column($kept['configurations']['variants'] ?? [], 'id')], $storeId);
            }

            return $this->withMoney($kept, $group, $storeId) + array_map(fn ($of) => $of[$id], $this->linkedOf([$id], $links, $group, $storeId));
        });
    }

    /**
     * Each card is kept alone, by the ID of its product, and all of a page are read from the cache with one request. So a product that is on
     * many pages, in many filters and in search is one entry. One short query says which were saved since; only those are read again.
     * Prices and stock are never kept, see money().
     */
    protected function keptCards(array $ids, int $group, int $storeId): array
    {
        // the rating is kept too: a new approved review changes the numbers of this query, and the card is read again
        $versions = $this->table('catalog_product_entity as e')
            ->leftJoin('review_entity_summary as s', fn ($join) => $join->on('s.entity_pk_value', '=', 'e.entity_id')->where('s.store_id', $storeId)
                ->whereIn('s.entity_type', fn ($type) => $type->from('review_entity')->select('entity_id')->where('entity_code', 'product')))
            ->whereIntegerInRaw('e.entity_id', Catalog::make()->shown($ids, $storeId))
            ->get(['e.entity_id', 'e.updated_at', 's.reviews_count', 's.rating_summary'])
            ->mapWithKeys(fn ($row) => [(int) $row->entity_id => "{$row->updated_at}|{$row->reviews_count}|{$row->rating_summary}"])->all();
        $versions = array_replace(array_intersect_key(array_flip($ids), $versions), $versions);
        $without = Fields::of(array_values(array_diff(self::CARD, self::MONEY)));
        $cards = Cache::make()->many(Cache::DATA, "card.{$storeId}", $versions, fn (array $missing) => array_column(
            $this->toCards($this->visible($missing, [2, 3, 4], $storeId)->get(), $group, $storeId, $without), null, 'id'), 'cat_p_');

        return Cache::make()->batch(fn () => $this->money(array_values(array_filter($cards)), $group, $storeId));
    }

    /** Puts the prices and the stock of now into cards. @param array[] $cards */
    protected function money(array $cards, int $group, int $storeId): array
    {
        if (! $ids = array_column($cards, 'id')) {
            return [];
        }
        $prices = $this->prices($ids, $group, $storeId);
        $sellable = array_flip(Stock::make()->sellable($ids, $storeId));

        return array_map(fn (array $card) => array_merge($card, $prices[$card['id']], ['in_stock' => isset($sellable[$card['id']])]), $cards);
    }

    /**
     * The prices and the stock of a kept product are never kept: they are read with one call and put into it, for the product itself,
     * its variants and the products of a grouped one.
     */
    protected function withMoney(array $product, int $group, int $storeId): array
    {
        $lists = array_intersect(['grouped'], array_keys($product));
        $cards = [$product['id'], ...array_merge([], ...array_map(fn ($list) => array_column($product[$list], 'id'), $lists))];
        $variants = array_column($product['configurations']['variants'] ?? [], 'id');

        return Cache::make()->batch(function () use ($product, $group, $storeId, $lists, $cards, $variants) {
            $prices = $this->prices($cards, $group, $storeId);
            $own = $variants ? Prices::make()->many($variants, $group, 1, $storeId) : [];
            $regular = $variants ? Prices::make()->regular($variants, $storeId) : [];
            $sellable = array_flip(Stock::make()->sellable([...$cards, ...$variants], $storeId));
            $fresh = fn (array $card) => array_merge($card, $prices[$card['id']], ['in_stock' => isset($sellable[$card['id']])]);
            $product = $fresh($product);
            foreach ($lists as $list) {
                $product[$list] = array_map($fresh, $product[$list]);
            }
            foreach ($variants as $at => $id) {
                $product['configurations']['variants'][$at] = array_merge($product['configurations']['variants'][$at], [
                    'price' => $own[$id] ?? null,
                    'old_price' => $this->oldPrice($own[$id] ?? null, $regular[$id] ?? null),
                    'in_stock' => isset($sellable[$id]),
                ]);
            }
            if (in_array($product['type'], ['simple', 'virtual', 'downloadable'], true)) {
                $product['tiers'] = $this->tiers($product['id'], $group, $storeId);
            }

            return $product;
        });
    }

    /** @return array of ['qty', 'price'] */
    protected function tiers(int $id, int $group, int $storeId): array
    {
        $tiers = Prices::make()->tiers($id, $group, $storeId);

        return array_map(fn ($qty, $price) => ['qty' => (float) $qty, 'price' => $price], array_keys($tiers), $tiers);
    }

    /**
     * What a product is, without its prices and stock, is kept while nothing of it has changed: Products::make()->keep(fn () => true)
     * One short query a page asks whether it has, see version(). The prices and the stock are read every time, see withMoney().
     *
     * @param  (\Closure(): bool)|null  $when  false reads everything, for example in a part of the store
     */
    public function keep(?\Closure $when): void
    {
        $this->keeps = $when;
    }

    /**
     * A few numbers that are others after a change of the product and of the products inside it, and after a new review. Magento writes
     * "updated_at" with a save and a mass update, but not into a configurable product when a product inside is saved, so those are asked too.
     */
    protected function version(int $id, int $storeId): string
    {
        // a grouped product has its products in the links. A join and not "in (select ... union ...)": for that MySQL reads all products
        $row = $this->db()->selectOne(
            'select i.changed, i.number, i.type_id, '
            // the number that Magento keeps ready, not a count of the reviews
            .'(select max(reviews_count * 1000 + rating_summary) from review_entity_summary where entity_pk_value = ? and store_id = ?) as rating, '
            .'(select count(*) from catalog_product_option where product_id = ?) as options, '
            .'(select max(option_id) from catalog_product_option where product_id = ?) as last_option '
            .'from (select max(e.updated_at) as changed, count(*) as number, max(case when e.entity_id = ? then e.type_id end) as type_id from ('
            .'select entity_id as id from catalog_product_entity where entity_id = ? '
            .'union all select product_id from catalog_product_super_link where parent_id = ? '
            .'union all select linked_product_id from catalog_product_link where product_id = ? and link_type_id = 3'
            .') x join catalog_product_entity e on e.entity_id = x.id) i',
            [$id, $storeId, $id, $id, $id, $id, $id, $id]
        );

        return implode('|', array_map('strval', (array) $row));
    }

    /** What a listener of CatalogFound hides of the product, such as from one customer group. Nobody listens: nothing is asked */
    protected function hidden(int $id, int $storeId): string
    {
        if (! $this->isHeard(CatalogFound::class)) {
            return '';
        }
        $ids = [$id, ...$this->db()->table('catalog_product_super_link')->where('parent_id', $id)->pluck('product_id')->all(),
            ...$this->db()->table('catalog_product_link')->where('product_id', $id)->where('link_type_id', 3)->pluck('linked_product_id')->all()];

        return implode(',', array_diff($ids, Catalog::make()->shown($ids, $storeId)));
    }

    /** Everything about a product with one call: get() with all PARTS */
    public function full(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): ?array
    {
        return $this->get($product, $group, $store, self::PARTS);
    }

    protected function main(int $id, int $group, int $storeId, Fields $fields): ?array
    {
        $row = $this->visible([$id], [2, 3, 4], $storeId)->selectAttributes(array_values(array_filter(self::TEXTS, fn ($code) => $fields->needs($code))))->first();
        if (! $row) {
            return null;
        }

        $isAlone = in_array($row->type_id, ['simple', 'virtual', 'downloadable'], true);

        return $this->toCards(new Collection([$row]), $group, $storeId, $fields)[0] + [
            'description' => Content::make()->html($row->description, $storeId),
            'short_description' => Content::make()->html($row->short_description, $storeId),
            'meta_title' => $row->meta_title ?: $row->name,
            'meta_description' => $row->meta_description,
            'tiers' => $isAlone && $fields->needs('tiers') ? $this->tiers($id, $group, $storeId) : [],
        ];
    }

    /**
     * Short data for a list, in the order of the IDs; the ones that a visitor cannot see are left out
     *
     * @param int[] $ids
     * @param string|string[]|Fields|null $fields only these from CARD; the rest is not read from the database
     * @return array of the arrays with the keys CARD
     */
    public function cards(array $ids, int $group = 0, int|string|null $store = null, string|array|Fields|null $fields = null): array
    {
        $storeId = $this->storeId($store);
        $fields = Fields::of($fields);
        $fields->check(self::CARD);
        if ($ids && $fields->isAll() && $this->keeps && ($this->keeps)()) {
            return $this->keptCards(array_values(array_unique(array_map('intval', $ids))), $group, $storeId);
        }
        $order = array_flip(array_values($ids));
        $rows = $ids ? $this->visible($ids, [2, 3, 4], $storeId)->get()->sortBy(fn ($row) => $order[$row->entity_id])->values() : new Collection;

        return $fields->pick($this->toCards($rows, $group, $storeId, $fields));
    }

    /**
     * For the page of a product: the prices, stock, pictures, addresses and ratings of it and of its related products are
     * read together, and then get(), gallery(), related(), upsell() and crosssell() have them. Only inside of Cache::batch().
     */
    public function prepare(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): void
    {
        if (! Cache::make()->inBatch()) {
            return;
        }
        $storeId = $this->storeId($store);
        $id = is_int($product) ? $product : $this->productId($product);
        $ids = array_values(array_unique([$id, ...array_merge([], ...array_values($this->linkedIds([$id])[$id] ?? []))]));
        Prices::make()->many($ids, $group, 1, $storeId);
        Prices::make()->regular($ids, $storeId);
        Stock::make()->sellable($ids, $storeId);
        $this->different($ids, $group, $storeId);
        $this->media($ids, $storeId);
        Urls::make()->many('product', $ids, $storeId);
        Reviews::make()->rows($ids, $storeId);
    }

    /**
     * Adds more to the products of a list, for all of them together, as load() of Eloquent does:
     *
     * Products::make()->load(Categories::make()->products(12)['items'], ['gallery', 'configurations', 'swatches'])
     *
     * @param array $items from cards(), or from anywhere else, with the key 'id'
     * @param string[] $parts from PARTS; these are the new keys, see the methods with the same names
     */
    public function load(array $items, array $parts, int $group = 0, int|string|null $store = null): array
    {
        $found = $this->parts(array_map('intval', array_column($items, 'id')), $parts, $group, $store);
        foreach ($items as &$item) {
            foreach ($parts as $part) {
                $item[$part] = $found[$part][$item['id']];
            }
        }

        return $items;
    }

    /**
     * Parts of many products by their IDs. Everything is read at once, and then every product takes its own part of it.
     *
     * @param int[] $ids
     * @param string[] $parts from PARTS
     * @return array<string, array<int, array>> part => [ID => the same as the method with this name gives]
     */
    public function parts(array $ids, array $parts, int $group = 0, int|string|null $store = null): array
    {
        $this->checkParts($parts);
        $storeId = $this->storeId($store);

        return Cache::make()->batch(function () use ($ids, $parts, $group, $storeId) {
            $this->types($ids);
            if (array_intersect(['configurations', 'swatches'], $parts)) {
                $variants = array_merge([], ...Catalog::make()->variantsOf($ids, $storeId));
                $options = array_merge([], ...array_map(fn ($one) => array_values($one['choice']), $variants));
            }
            if (in_array('configurations', $parts, true)) {
                $inside = array_column($variants, 'id');
                $this->variantRows($inside, $storeId);
                Prices::make()->many($inside, $group, 1, $storeId);
                Stock::make()->sellable($inside, $storeId);
                $this->attributeLabels(array_column($options, 'attribute'), $storeId);
                $this->optionRows(array_column($options, 'value'), $storeId);
            }
            if (in_array('swatches', $parts, true)) {
                $this->swatchesOf(array_column($options, 'value'), $storeId);
            }
            $links = $this->linkedOf($ids, array_values(array_intersect(array_keys(self::LINKS), $parts)), $group, $storeId);
            $found = [];
            foreach ($parts as $part) {
                $found[$part] = match ($part) {
                    'gallery' => $this->galleries($ids, $storeId),
                    'configurations' => array_combine($ids, array_map(fn ($id) => $this->choices($id, $group, $storeId), $ids)),
                    'swatches' => array_combine($ids, array_map(fn ($id) => $this->swatches($id, $storeId), $ids)),
                    'attributes' => $this->attributesOf($ids, $storeId),
                    'options' => Options::make()->many($ids, $storeId),
                    'grouped' => $this->groupedOf($ids, $group, $storeId),
                    default => $links[$part],
                } + array_fill_keys($ids, []);
            }

            return $found;
        });
    }

    protected function checkParts(array $parts): void
    {
        if ($unknown = array_diff($parts, self::PARTS)) {
            throw new ModuleException('A product has no part "'.reset($unknown).'", there are '.implode(', ', self::PARTS));
        }
    }

    /**
     * What products cost now, in short; the rules are in Prices
     *
     * @param int[] $ids
     * @return array<int, array{price: ?float, old_price: ?float, is_from: bool}> "is_from": the variants have different prices
     */
    public function prices(array $ids, int $group = 0, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return Cache::make()->batch(function () use ($ids, $group, $storeId) {
            $prices = Prices::make()->many($ids, $group, 1, $storeId);
            $regular = Prices::make()->regular($ids, $storeId);
            $different = $this->different($ids, $group, $storeId);

            return array_combine($ids, array_map(fn ($id) => [
                'price' => $prices[$id] ?? null,
                'old_price' => $this->oldPrice($prices[$id] ?? null, $regular[$id] ?? null),
                'is_from' => isset($different[$id]),
            ], $ids));
        });
    }

    /**
     * Everything to choose in a configurable product
     *
     * @return array{attributes: array, variants: array} an attribute has 'code', 'label' and 'options' (['id', 'label']);
     *   a variant has 'options' (code => ID of the option), 'id', 'sku', 'price', 'old_price', 'in_stock' and 'image'
     */
    public function configurations(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return Cache::make()->batch(fn () => $this->choices($product, $group, $this->storeId($store)));
    }

    protected function choices(int|string|CatalogProductEntity $product, int $group, int $storeId): array
    {
        $variants = Catalog::make()->variants($product, $storeId);
        $ids = array_column($variants, 'id');
        if (! $ids) {
            return ['attributes' => [], 'variants' => []];
        }
        $rows = $this->variantRows($ids, $storeId);
        $prices = Prices::make()->many($ids, $group, 1, $storeId);
        $regular = Prices::make()->regular($ids, $storeId);
        $sellable = array_flip(Stock::make()->sellable($ids, $storeId));
        $attributes = $result = [];
        foreach ($variants as ['id' => $id, 'choice' => $choice]) {
            foreach ($choice as $code => $option) {
                $attributes[$code]['id'] = $option['attribute'];
                $attributes[$code]['options'][$option['value']] = $option['label'];
            }
            $result[] = [
                'id' => $id,
                'sku' => $rows[$id]->sku,
                'options' => array_map(fn ($option) => $option['value'], $choice),
                'price' => $prices[$id] ?? null,
                'old_price' => $this->oldPrice($prices[$id] ?? null, $regular[$id] ?? null),
                'in_stock' => isset($sellable[$id]),
                'image' => $this->image($rows[$id]->image, $storeId),
            ];
        }
        $labels = $this->attributeLabels(array_column($attributes, 'id'), $storeId);
        $order = $this->optionOrder(array_merge(...array_map(fn ($one) => array_keys($one['options']), array_values($attributes))), $storeId);
        $list = [];
        foreach ($attributes as $code => $attribute) {
            $options = [];
            foreach ($attribute['options'] as $id => $label) {
                $options[] = ['id' => $id, 'label' => $label];
            }
            usort($options, fn ($a, $b) => [$order[$a['id']] ?? 0, $a['id']] <=> [$order[$b['id']] ?? 0, $b['id']]);
            $list[] = ['code' => $code, 'label' => $labels[$attribute['id']] ?? $code, 'options' => $options];
        }

        return ['attributes' => $list, 'variants' => $result];
    }

    protected function variantRows(array $ids, int $storeId): array
    {
        return Cache::make()->each("variant.{$storeId}", $ids, fn ($missing) => array_map(fn ($row) => (object) $row,
            Values::read(new CatalogProductEntity(), $missing, ['sku', 'image'], $storeId)));
    }

    /**
     * How the options look
     *
     * @return array code of the attribute => [ID of the option => ['type' => 'color', 'image' or 'text', 'value' => '#1857f7']]
     */
    public function swatches(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        $codes = [];
        foreach (Catalog::make()->variants($product, $storeId) as $variant) {
            foreach ($variant['choice'] as $code => $option) {
                $codes[$option['value']] = $code;
            }
        }
        $result = [];
        foreach ($this->swatchesOf(array_keys($codes), $storeId) as $id => $swatch) {
            $result[$codes[$id]][$id] = $swatch;
        }

        return $result;
    }

    /**
     * Swatches of any options, also for the filters of a category
     *
     * @param int[] $optionIds
     */
    public function swatchesOf(array $optionIds, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        // the addresses of the pictures need the settings
        return Cache::make()->batch(fn () => Cache::make()->each("swatches.{$storeId}", $optionIds, fn ($missing) => $this->readSwatches($missing, $storeId)));
    }

    /**
     * The names, the order and the swatches of all options of these attributes are kept, as Magento keeps the configuration of its attributes, and
     * the other methods here do not ask the database for them. An option that is newer is read as before.
     *
     * @param int[] $attributeIds
     */
    public function keepOptions(array $attributeIds, int $storeId): void
    {
        $kept = Cache::make()->remember(Cache::DATA, "options.{$storeId}.".implode(',', $attributeIds), function () use ($attributeIds, $storeId) {
            $ids = $this->table('eav_attribute_option')->whereIntegerInRaw('attribute_id', $attributeIds)->pluck('option_id')->all();

            return [
                'options' => array_map(fn ($row) => (array) $row, $this->optionRows($ids, $storeId)),
                // null: it has none, and nobody has to ask
                'swatches' => $this->swatchesOf($ids, $storeId) + array_fill_keys($ids, null),
                'labels' => array_map(fn ($row) => (array) $row, $this->labelRows($attributeIds, $storeId)),
            ];
            // the pictures of the swatches have this address in them
        }, ['eav'], fn () => Urls::make()->media('attribute/swatch/', $storeId));
        Cache::make()->know("options.{$storeId}", array_map(fn ($row) => (object) $row, $kept['options']));
        Cache::make()->know("swatches.{$storeId}", $kept['swatches']);
        Cache::make()->know("labels.{$storeId}", array_map(fn ($row) => (object) $row, $kept['labels']));
    }

    protected function readSwatches(array $optionIds, int $storeId): array
    {
        $rows = $this->table('eav_attribute_option_swatch')->whereIntegerInRaw('option_id', $optionIds)
            ->whereIn('store_id', [0, $storeId])->orderBy('store_id')->orderBy('option_id')->get();
        $result = [];
        foreach ($rows as $row) {
            if ((string) $row->value === '') {
                // nothing is set for this store, or the swatch is empty
                continue;
            }
            $result[$row->option_id] = match ((int) $row->type) {
                1 => ['type' => 'color', 'value' => $row->value],
                2 => ['type' => 'image', 'value' => Urls::make()->media('attribute/swatch/'.ltrim($row->value, '/'), $storeId)],
                default => ['type' => 'text', 'value' => $row->value],
            };
        }

        return $result;
    }

    /**
     * Pictures and videos in their order, without the hidden ones. The files are the originals, not resized.
     *
     * @return array of ['image', 'label', 'is_main', 'video' => address or null]
     */
    public function gallery(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = $this->productId($product);

        return $this->galleries([$id], $store)[$id] ?? [];
    }

    /** @param int[] $ids @return array ID => the same as gallery(); a product without pictures is not here */
    public function galleries(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return array_map(fn ($gallery) => $gallery->toArray(), array_filter(Gallery::ofProducts($ids, $storeId), fn ($gallery) => $gallery->isNotEmpty()));
    }

    /** "Related Products", see cards() for the fields */
    public function related(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return $this->linked($product, 'related', $group, $store);
    }

    /** "We found other products you might like!" */
    public function upsell(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return $this->linked($product, 'upsell', $group, $store);
    }

    /** For the page of the cart */
    public function crosssell(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return $this->linked($product, 'crosssell', $group, $store);
    }

    /**
     * Only the IDs of the linked products that can be shown and bought, for many products at once
     *
     * @param int[] $ids
     * @param string $type related, upsell or crosssell
     * @return array<int, int[]> ID => IDs in their order
     */
    public function linkedTo(array $ids, string $type, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return Cache::make()->batch(function () use ($ids, $type, $storeId) {
            $links = array_map(fn ($of) => $of[self::LINKS[$type]] ?? [], $this->linkedIds($ids));
            $all = array_values(array_unique(array_merge([], ...array_values($links))));
            $shown = $all ? array_flip(Stock::make()->sellable($this->visible($all, [2, 3, 4], $storeId)->pluck('entity_id')->map(fn ($id) => (int) $id)->all(), $storeId)) : [];

            return array_replace(array_fill_keys($ids, []), array_map(fn ($of) => array_values(array_filter($of, fn ($id) => isset($shown[$id]))), $links));
        });
    }

    /** Customizable options: an engraving, the date of a ticket. See Options::of() */
    public function options(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return Options::make()->of($product, $store);
    }

    /** Products inside a grouped product, with their usual quantities */
    public function grouped(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        $id = $this->productId($product);

        return $this->groupedOf([$id], $group, $this->storeId($store))[$id] ?? [];
    }

    protected function groupedOf(array $ids, int $group, int $storeId): array
    {
        if (! $children = Catalog::make()->children($ids, 'grouped', $storeId)) {
            return [];
        }
        $links = $this->links(array_keys($children), [3])
            ->leftJoin('catalog_product_link_attribute as qa', fn ($join) => $join
                ->on('qa.link_type_id', '=', 'l.link_type_id')->where('qa.product_link_attribute_code', 'qty'))
            ->leftJoin('catalog_product_link_attribute_decimal as q', fn ($join) => $join
                ->on('q.link_id', '=', 'l.link_id')->on('q.product_link_attribute_id', '=', 'qa.product_link_attribute_id'))
            ->get(['l.product_id', 'l.linked_product_id', 'q.value']);
        // its products can be hidden, they are shown on this page only
        $rows = $this->visible(array_values(array_unique(array_merge(...array_values($children)))), [1, 2, 3, 4], $storeId)->get();
        $cards = array_column($this->toCards($rows, $group, $storeId), null, 'id');
        $result = [];
        foreach ($links as $link) {
            if (in_array((int) $link->linked_product_id, $children[$link->product_id], true) && isset($cards[$link->linked_product_id])) {
                $result[(int) $link->product_id][] = $cards[$link->linked_product_id] + ['qty' => (float) $link->value];
            }
        }

        return $result;
    }

    /**
     * The table "More Information"
     *
     * @return array of ['code', 'label', 'value']
     */
    public function attributes(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = $this->productId($product);

        return $this->attributesOf([$id], $this->storeId($store))[$id];
    }

    /**
     * The attributes with "Comparable on Storefront", in their order
     *
     * @return array of ['code', 'label', 'is_html', 'values' => [ID of the product => text]]
     */
    public function comparable(array $ids, int|string|null $store = null): array
    {
        return $ids ? $this->attributeRows($ids, $this->storeId($store), 'is_comparable') : [];
    }

    protected function attributesOf(array $ids, int $storeId): array
    {
        $result = array_fill_keys($ids, []);
        foreach ($this->attributeRows($ids, $storeId, 'is_visible_on_front') as $row) {
            foreach ($row['values'] as $id => $value) {
                $result[$id][] = ['code' => $row['code'], 'label' => $row['label'], 'value' => $value];
            }
        }

        return $result;
    }

    /** @param string $flag the column that chooses the attributes. Those that no product has are left out */
    protected function attributeRows(array $ids, int $storeId, string $flag): array
    {
        $attributes = $this->table('eav_attribute as a')->join('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where("c.{$flag}", 1)->orderBy('c.position')->orderBy('a.attribute_id')
            ->get(['a.attribute_id', 'a.attribute_code', 'a.frontend_input', 'c.is_html_allowed_on_front']);
        $read = Values::read(new CatalogProductEntity(), $ids, $attributes->pluck('attribute_code')->all(), $storeId);
        $labels = $this->attributeLabels($attributes->pluck('attribute_id')->all(), $storeId);
        $optionIds = [];
        foreach ($attributes->whereIn('frontend_input', ['select', 'multiselect'])->pluck('attribute_code') as $code) {
            foreach (array_column($read, $code) as $value) {
                array_push($optionIds, ...array_filter(explode(',', (string) $value), 'ctype_digit'));
            }
        }
        $options = $this->optionLabels($optionIds, $storeId);
        $rows = [];
        foreach ($attributes as $attribute) {
            $values = array_filter(array_map(fn ($row) => $row[$attribute->attribute_code], $read), fn ($value) => $value !== null && $value !== '');
            if ($values) {
                $rows[] = [
                    'code' => $attribute->attribute_code,
                    'label' => $labels[$attribute->attribute_id] ?? $attribute->attribute_code,
                    'is_html' => (bool) $attribute->is_html_allowed_on_front,
                    'values' => array_map(fn ($value) => $this->attributeText($attribute->frontend_input, $value, $options), $values),
                ];
            }
        }

        return $rows;
    }

    protected function attributeText(?string $input, mixed $value, array $options): string
    {
        return match (true) {
            $input === 'boolean' => $value ? 'Yes' : 'No',
            in_array($input, ['select', 'multiselect'], true) => implode(', ', array_map(fn ($option) => $options[$option] ?? $option, explode(',', (string) $value))),
            default => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value,
        };
    }

    // for the other modules

    /** @param string[] $skus @return int[] in the same order, without those that the shop does not have */
    public function idsOf(array $skus): array
    {
        $ids = $this->table('catalog_product_entity')->whereIn('sku', $skus)->pluck('entity_id', 'sku')->all();

        return array_values(array_map('intval', array_intersect_key(array_replace(array_flip($skus), $ids), $ids)));
    }

    /** @return array ID of the attribute => its name in the store */
    public function attributeLabels(array $ids, int $storeId): array
    {
        return array_map(fn ($one) => $one->label ?: $one->frontend_label, $this->labelRows($ids, $storeId));
    }

    protected function labelRows(array $ids, int $storeId): array
    {
        return Cache::make()->each("labels.{$storeId}", $ids, fn ($missing) => $this->table('eav_attribute as a')
            ->leftJoin('eav_attribute_label as l', fn ($join) => $join->on('l.attribute_id', '=', 'a.attribute_id')->where('l.store_id', $storeId))
            ->whereIntegerInRaw('a.attribute_id', $missing)
            ->get(['a.attribute_id', 'a.frontend_label', 'l.value as label'])->keyBy('attribute_id')->all());
    }

    /** @return array ID of the option => its name in the store */
    public function optionLabels(array $ids, int $storeId): array
    {
        return array_filter(array_map(fn ($one) => $one->label, $this->optionRows($ids, $storeId)), fn ($label) => $label !== null);
    }

    /** @return array ID of the option => its place in the list */
    public function optionOrder(array $ids, int $storeId): array
    {
        return array_map(fn ($one) => (int) $one->sort_order, $this->optionRows($ids, $storeId));
    }

    protected function optionRows(array $ids, int $storeId): array
    {
        return Cache::make()->each("options.{$storeId}", $ids, fn ($missing) => $this->table('eav_attribute_option as o')
            ->leftJoin('eav_attribute_option_value as v', fn ($join) => $join->on('v.option_id', '=', 'o.option_id')
                ->whereIntegerInRaw('v.store_id', [0, $storeId]))
            // the name for the store comes later and wins
            ->whereIntegerInRaw('o.option_id', $missing)->orderBy('v.store_id')
            ->get(['o.option_id', 'o.sort_order', 'v.value as label'])->keyBy('option_id')->all());
    }

    /** @return array ID => address of the main image, also for products that are not in the catalog alone; without one there is no key */
    public function images(array $ids, int|string|null $store = null): array
    {
        return Cache::make()->batch(fn () => $this->mainImages($ids, $this->storeId($store)));
    }

    protected function mainImages(array $ids, int $storeId): array
    {
        return CatalogProductEntity::forStore($storeId)->withDocuments()->select(['entity_id'])->selectAttributes(['image', 'small_image'])
            ->whereIntegerInRaw('entity_id', $ids)->get()
            ->mapWithKeys(fn ($row) => [(int) $row->entity_id => $this->image($row->small_image, $storeId) ?? $this->image($row->image, $storeId)])
            ->filter()->all();
    }

    /**
     * The pictures and videos of the products: a card takes the second photo from here, and Laragento\Media\Gallery takes everything,
     * so they are read once
     *
     * @return array ID => list of ['file', 'label', 'video'] in their order, without the hidden ones
     */
    public function media(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return Cache::make()->each("media.{$storeId}", $ids, fn ($missing) => $this->readMedia($missing, $storeId));
    }

    protected function readMedia(array $ids, int $storeId): array
    {
        $values = $this->table('catalog_product_entity_media_gallery_value_to_entity as e')
            ->join('catalog_product_entity_media_gallery as g', 'g.value_id', '=', 'e.value_id')
            ->leftJoin('catalog_product_entity_media_gallery_value as v', fn ($join) => $join->on('v.value_id', '=', 'g.value_id')
                ->on('v.entity_id', '=', 'e.entity_id')->whereIntegerInRaw('v.store_id', [0, $storeId]))
            ->whereIntegerInRaw('e.entity_id', $ids)->where('g.disabled', 0)->orderBy('v.store_id')
            ->get(['e.entity_id', 'g.value_id', 'g.value', 'g.media_type', 'v.label', 'v.position', 'v.disabled']);
        $videoIds = $values->where('media_type', '!=', 'image')->pluck('value_id')->unique()->values();
        $videos = $videoIds->isNotEmpty() ? $this->table('catalog_product_entity_media_gallery_value_video')
            ->whereIntegerInRaw('value_id', $videoIds)
            ->whereIn('store_id', [0, $storeId])->orderBy('store_id')->pluck('url', 'value_id') : [];
        $media = $order = [];
        foreach ($values->groupBy(['entity_id', 'value_id']) as $id => $pictures) {
            $media[$id] = [];
            foreach ($pictures as $valueId => $rows) {
                // the row of the store wins, but an empty field is taken from the row of all stores
                $field = fn (string $name) => $rows->pluck($name)->whereNotNull()->last();
                if (! $field('disabled')) {
                    $order[$valueId] = [(int) $field('position'), $valueId];
                    $media[$id][$valueId] = ['file' => $rows[0]->value, 'label' => $field('label'), 'video' => $videos[$valueId] ?? null];
                }
            }
            uksort($media[$id], fn ($a, $b) => $order[$a] <=> $order[$b]);
            $media[$id] = array_values($media[$id]);
        }

        return $media;
    }

    /** @return array ID => the file of the main photo */
    public function mainFiles(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return Cache::make()->each("main_file.{$storeId}", $ids, fn ($missing) => CatalogProductEntity::forStore($storeId)
            ->select(['entity_id'])->selectAttributes(['image'])->whereIntegerInRaw('entity_id', $missing)->pluck('image', 'entity_id')->all());
    }

    /** Address of a photo; Magento writes "no_selection" when there is none */
    public function image(?string $file, int|string|null $store = null): ?string
    {
        return $file === null || $file === '' || $file === 'no_selection'
            ? null : Urls::make()->media('catalog/product/'.ltrim($file, '/'), $store);
    }

    // inside

    protected function visible(array $ids, array $visibility, int $storeId)
    {
        return CatalogProductEntity::forStore($storeId)->withDocuments()
            ->select(['entity_id', 'sku', 'type_id', 'required_options'])->selectAttributes(['name', 'image', 'small_image'])
            ->whereIntegerInRaw('entity_id', Catalog::make()->shown($ids, $storeId))
            ->whereAttribute('status', 1)->whereAttributeIn('visibility', $visibility)
            ->whereIn('entity_id', $this->table('catalog_product_website')->select('product_id')
                ->where('website_id', $this->websiteId($storeId)));
    }

    protected function toCards(Collection $rows, int $group, int $storeId, ?Fields $fields = null): array
    {
        return Cache::make()->batch(fn () => $this->withDetails($rows, $group, $storeId, $fields ?? Fields::of(null)));
    }

    /** A field that nobody needs is null */
    protected function withDetails(Collection $rows, int $group, int $storeId, Fields $fields): array
    {
        $ids = $rows->pluck('entity_id')->all();
        if (! $ids) {
            return [];
        }
        Cache::make()->tag(...array_map(fn ($id) => "cat_p_{$id}", $ids));
        Cache::make()->know('types', $rows->pluck('type_id', 'entity_id')->all());
        $prices = $fields->needs('price', 'is_from', 'old_price') ? $this->prices($ids, $group, $storeId) : [];
        $sellable = $fields->needs('in_stock') ? array_flip(Stock::make()->sellable($ids, $storeId)) : [];
        Cache::make()->know("main_file.{$storeId}", $rows->pluck('image', 'entity_id')->all());
        $media = $fields->needs('second_image') ? $this->media($ids, $storeId) : [];
        // the first photo that is not on the card already
        $second = fn ($row) => array_values(array_filter(array_column(array_filter($media[$row->entity_id] ?? [], fn ($one) => $one['video'] === null), 'file'),
            fn ($file) => ! in_array($file, [$row->small_image, $row->image], true)))[0] ?? null;
        $urls = $fields->needs('url') ? Urls::make()->many('product', $ids, $storeId) : [];
        $ratings = $fields->needs('rating', 'reviews') ? Reviews::make()->rows($ids, $storeId) : [];

        return $rows->map(fn ($row) => [
            'id' => $row->entity_id,
            'sku' => $row->sku,
            'type' => $row->type_id,
            'name' => $row->name,
            'url' => $urls[$row->entity_id] ?? null,
            'image' => $this->image($row->small_image, $storeId) ?? $this->image($row->image, $storeId),
            // another photo, for example to show it under the mouse
            'second_image' => $this->image($second($row), $storeId),
            'price' => $prices[$row->entity_id]['price'] ?? null,
            // do the variants of the product have different prices? Then the price is "from"
            'is_from' => $prices[$row->entity_id]['is_from'] ?? null,
            'old_price' => $prices[$row->entity_id]['old_price'] ?? null,
            'in_stock' => isset($sellable[$row->entity_id]),
            // a size or an engraving: it cannot be added to a cart from a list
            'must_choose' => $row->type_id === 'configurable' || (bool) $row->required_options,
            // from 0 to 100
            'rating' => isset($ratings[$row->entity_id]) ? (int) $ratings[$row->entity_id]->rating_summary : null,
            'reviews' => (int) ($ratings[$row->entity_id]->reviews_count ?? 0),
        ])->all();
    }

    protected function linked(int|string|CatalogProductEntity $product, string $type, int $group, int|string|null $store): array
    {
        $id = $this->productId($product);

        return $this->linkedOf([$id], [$type], $group, $this->storeId($store))[$type][$id] ?? [];
    }

    /** @return array type => [ID => cards]; all the products are read together */
    protected function linkedOf(array $ids, array $types, int $group, int $storeId): array
    {
        if (! $types) {
            return [];
        }
        $links = $this->linkedIds($ids);
        $wanted = array_map(fn ($of) => array_merge([], ...array_values(array_intersect_key($of, array_flip(array_map(fn ($type) => self::LINKS[$type], $types))))), $links);
        $cards = array_column($this->cards(array_values(array_unique(array_merge([], ...array_values($wanted)))), $group, $storeId), null, 'id');
        if (! Settings::make()->isOn('cataloginventory/options/show_out_of_stock', $storeId)) {
            $cards = array_filter($cards, fn ($card) => $card['in_stock']);
        }
        $result = array_fill_keys($types, []);
        foreach ($types as $type) {
            foreach ($ids as $id) {
                $result[$type][$id] = array_values(array_filter(array_map(fn ($linked) => $cards[$linked] ?? null, $links[$id][self::LINKS[$type]] ?? [])));
            }
        }

        return $result;
    }

    /** @return array ID => [type of the link => IDs]; the three lists are read together */
    protected function linkedIds(array $ids): array
    {
        return Cache::make()->each('links', $ids, function ($missing) {
            $links = [];
            $rows = $this->links($missing, array_values(self::LINKS))->join('catalog_product_entity as e', 'e.entity_id', '=', 'l.linked_product_id')
                ->get(['l.product_id', 'l.link_type_id', 'l.linked_product_id', 'e.type_id']);
            foreach ($rows as $row) {
                $links[(int) $row->product_id][(int) $row->link_type_id][] = (int) $row->linked_product_id;
            }
            // the prices ask for the types next
            Cache::make()->know('types', $rows->pluck('type_id', 'linked_product_id')->all());

            return $links;
        });
    }

    /** Products whose variants have different prices */
    protected function different(array $ids, int $group, int $storeId): array
    {
        $websiteId = $this->websiteId($storeId);

        return Cache::make()->each("different.{$websiteId}.{$group}", $ids, fn ($missing) => $this->table('catalog_product_index_price')
            ->whereIntegerInRaw('entity_id', $missing)->where('customer_group_id', $group)
            ->where('website_id', $websiteId)->whereColumn('max_price', '>', 'min_price')->pluck('entity_id', 'entity_id')->all(), isLive: true);
    }

    protected function links(array $ids, array $types)
    {
        return $this->table('catalog_product_link as l')
            ->leftJoin('catalog_product_link_attribute as pa', fn ($join) => $join
                ->on('pa.link_type_id', '=', 'l.link_type_id')->where('pa.product_link_attribute_code', 'position'))
            ->leftJoin('catalog_product_link_attribute_int as p', fn ($join) => $join
                ->on('p.link_id', '=', 'l.link_id')->on('p.product_link_attribute_id', '=', 'pa.product_link_attribute_id'))
            ->whereIntegerInRaw('l.product_id', $ids)->whereIn('l.link_type_id', $types)
            ->orderByRaw('COALESCE(p.value, 0)')->orderBy('l.link_id');
    }

    protected function oldPrice(?float $price, ?float $regular): ?float
    {
        return $price !== null && $regular !== null && $regular > $price + 0.0001 ? $regular : null;
    }
}
