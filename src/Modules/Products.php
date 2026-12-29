<?php

namespace Laragento\Modules;

use Illuminate\Support\Collection;
use Laragento\Fields;
use Laragento\Eav\Values;
use Laragento\Media\Gallery;
use Laragento\Models\CatalogProductEntity;

/**
 * Everything for the page of a product. Every part is an array that is ready for JSON, so the page can load first and the
 * rest later:
 *
 * Products::get('MH01')             name, price, description, picture
 * Products::configurations('MH01')  sizes and colors with their prices, stock and pictures
 * Products::swatches('MH01')        colors and pictures of the options
 * Products::gallery('MH01')         all pictures and videos
 * Options::of('MH01')               an engraving, a gift wrapping and other customizable options
 * Products::related('MH01')         other products, also upsell() and crosssell()
 * Products::full('MH01')            all of them together
 * Products::get('MH01', fields: ['price'])   nothing but the price
 */
class Products extends Module
{
    private const LINKS = ['related' => 1, 'upsell' => 4, 'crosssell' => 5];

    /** What can be added to a product: the names of the methods and of the keys */
    public const CARD = ['id', 'sku', 'type', 'name', 'url', 'image', 'second_image', 'price', 'is_from', 'old_price', 'in_stock', 'must_choose', 'rating', 'reviews'];

    private const TEXTS = ['description', 'short_description', 'meta_title', 'meta_description'];

    public const PARTS = ['gallery', 'configurations', 'swatches', 'attributes', 'options', 'related', 'upsell', 'crosssell', 'grouped'];

    /**
     * The main part of the page; null when a visitor cannot open it: switched off, hidden or of another website
     *
     * @param string[] $with what to add, see PARTS: Products::get('MH01', with: ['gallery', 'related'])
     * @param string|string[]|Fields|null $fields only these, also from PARTS: Products::get('MH01', fields: ['name', 'price', 'gallery.image']).
     *   and what is in $with. The rest is not read from the database
     */
    public static function get(
        int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null, array $with = [], string|array|Fields|null $fields = null
    ): ?array {
        $storeId = static::storeId($store);
        static::checkParts($with);
        $fields = Fields::of($fields);
        if (! $fields->isAll()) {
            $fields->check([...self::CARD, ...self::TEXTS, 'tiers', ...self::PARTS]);
            $fields = $fields->plus(...$with);
            $with = array_values(array_filter(self::PARTS, fn ($part) => $fields->needs($part)));
        }
        try {
            // main() finds out whether an ID exists
            $id = is_int($product) ? $product : static::productId($product);
        } catch (ModuleException) {
            return null;
        }

        return Cache::batch(function () use ($id, $group, $storeId, $with, $fields) {
            if ($fields->isAll() && array_intersect(array_keys(self::LINKS), $with)) {
                static::prepare($id, $group, $storeId);
            }
            $main = static::main($id, $group, $storeId, $fields);

            return $fields->pick($main && $with ? static::load([$main], $with, $group, $storeId)[0] : $main);
        });
    }

    /** Everything about a product with one call: get() with all PARTS */
    public static function full(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): ?array
    {
        return static::get($product, $group, $store, self::PARTS);
    }

    private static function main(int $id, int $group, int $storeId, Fields $fields): ?array
    {
        $row = static::visible([$id], [2, 3, 4], $storeId)->selectAttributes(array_values(array_filter(self::TEXTS, fn ($code) => $fields->needs($code))))->first();
        if (! $row) {
            return null;
        }

        $isAlone = in_array($row->type_id, ['simple', 'virtual', 'downloadable'], true);

        return static::toCards(new Collection([$row]), $group, $storeId, $fields)[0] + [
            'description' => Content::html($row->description, $storeId),
            'short_description' => Content::html($row->short_description, $storeId),
            'meta_title' => $row->meta_title ?: $row->name,
            'meta_description' => $row->meta_description,
            'tiers' => $isAlone && $fields->needs('tiers')
                ? array_map(
                    fn ($qty, $price) => ['qty' => (float) $qty, 'price' => $price],
                    array_keys($tiers = Prices::tiers($id, $group, $storeId)),
                    $tiers
                ) : [],
        ];
    }

    /**
     * Short data for a list, in the order of the IDs; the ones that a visitor cannot see are left out
     *
     * @param int[] $ids
     * @param string|string[]|Fields|null $fields only these from CARD; the rest is not read from the database
     * @return array of the arrays with the keys CARD
     */
    public static function cards(array $ids, int $group = 0, int|string|null $store = null, string|array|Fields|null $fields = null): array
    {
        $storeId = static::storeId($store);
        $fields = Fields::of($fields);
        $fields->check(self::CARD);
        $order = array_flip(array_values($ids));
        $rows = $ids ? static::visible($ids, [2, 3, 4], $storeId)->get()->sortBy(fn ($row) => $order[$row->entity_id])->values() : new Collection;

        return $fields->pick(static::toCards($rows, $group, $storeId, $fields));
    }

    /**
     * For the page of a product: the prices, stock, pictures, addresses and ratings of it and of its related products are
     * read together, and then get(), gallery(), related(), upsell() and crosssell() have them. Only inside of Cache::batch().
     */
    public static function prepare(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): void
    {
        if (! Cache::inBatch()) {
            return;
        }
        $storeId = static::storeId($store);
        $id = is_int($product) ? $product : static::productId($product);
        $ids = array_values(array_unique([$id, ...array_merge([], ...array_values(static::linkedIds([$id])[$id] ?? []))]));
        Prices::many($ids, $group, 1, $storeId);
        Prices::regular($ids, $storeId);
        Stock::sellable($ids, $storeId);
        static::different($ids, $group, $storeId);
        static::media($ids, $storeId);
        Urls::many('product', $ids, $storeId);
        Reviews::rows($ids, $storeId);
    }

    /**
     * Adds more to the products of a list, for all of them together, as load() of Eloquent does:
     *
     * Products::load(Categories::products(12)['items'], ['gallery', 'configurations', 'swatches'])
     *
     * @param array $items from cards(), or from anywhere else, with the key 'id'
     * @param string[] $parts from PARTS; these are the new keys, see the methods with the same names
     */
    public static function load(array $items, array $parts, int $group = 0, int|string|null $store = null): array
    {
        $found = static::parts(array_map('intval', array_column($items, 'id')), $parts, $group, $store);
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
    public static function parts(array $ids, array $parts, int $group = 0, int|string|null $store = null): array
    {
        static::checkParts($parts);
        $storeId = static::storeId($store);

        return Cache::batch(function () use ($ids, $parts, $group, $storeId) {
            static::types($ids);
            if (array_intersect(['configurations', 'swatches'], $parts)) {
                $variants = array_merge([], ...Catalog::variantsOf($ids, $storeId));
                $options = array_merge([], ...array_map(fn ($one) => array_values($one['choice']), $variants));
            }
            if (in_array('configurations', $parts, true)) {
                $inside = array_column($variants, 'id');
                static::variantRows($inside, $storeId);
                Prices::many($inside, $group, 1, $storeId);
                Stock::sellable($inside, $storeId);
                static::attributeLabels(array_column($options, 'attribute'), $storeId);
                static::optionRows(array_column($options, 'value'), $storeId);
            }
            if (in_array('swatches', $parts, true)) {
                static::swatchesOf(array_column($options, 'value'), $storeId);
            }
            $links = static::linkedOf($ids, array_values(array_intersect(array_keys(self::LINKS), $parts)), $group, $storeId);
            $found = [];
            foreach ($parts as $part) {
                $found[$part] = match ($part) {
                    'gallery' => static::galleries($ids, $storeId),
                    'configurations' => array_combine($ids, array_map(fn ($id) => static::choices($id, $group, $storeId), $ids)),
                    'swatches' => array_combine($ids, array_map(fn ($id) => static::swatches($id, $storeId), $ids)),
                    'attributes' => static::attributesOf($ids, $storeId),
                    'options' => Options::many($ids, $storeId),
                    'grouped' => static::groupedOf($ids, $group, $storeId),
                    default => $links[$part],
                } + array_fill_keys($ids, []);
            }

            return $found;
        });
    }

    private static function checkParts(array $parts): void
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
    public static function prices(array $ids, int $group = 0, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);

        return Cache::batch(function () use ($ids, $group, $storeId) {
            $prices = Prices::many($ids, $group, 1, $storeId);
            $regular = Prices::regular($ids, $storeId);
            $different = static::different($ids, $group, $storeId);

            return array_combine($ids, array_map(fn ($id) => [
                'price' => $prices[$id] ?? null,
                'old_price' => static::oldPrice($prices[$id] ?? null, $regular[$id] ?? null),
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
    public static function configurations(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return Cache::batch(fn () => static::choices($product, $group, static::storeId($store)));
    }

    private static function choices(int|string|CatalogProductEntity $product, int $group, int $storeId): array
    {
        $variants = Catalog::variants($product, $storeId);
        $ids = array_column($variants, 'id');
        if (! $ids) {
            return ['attributes' => [], 'variants' => []];
        }
        $rows = static::variantRows($ids, $storeId);
        $prices = Prices::many($ids, $group, 1, $storeId);
        $regular = Prices::regular($ids, $storeId);
        $sellable = array_flip(Stock::sellable($ids, $storeId));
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
                'old_price' => static::oldPrice($prices[$id] ?? null, $regular[$id] ?? null),
                'in_stock' => isset($sellable[$id]),
                'image' => static::image($rows[$id]->image, $storeId),
            ];
        }
        $labels = static::attributeLabels(array_column($attributes, 'id'), $storeId);
        $order = static::optionOrder(array_merge(...array_map(fn ($one) => array_keys($one['options']), array_values($attributes))), $storeId);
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

    private static function variantRows(array $ids, int $storeId): array
    {
        return Cache::each("variant.{$storeId}", $ids, fn ($missing) => array_map(fn ($row) => (object) $row,
            Values::read(new CatalogProductEntity(), $missing, ['sku', 'image'], $storeId)));
    }

    /**
     * How the options look
     *
     * @return array code of the attribute => [ID of the option => ['type' => 'color', 'image' or 'text', 'value' => '#1857f7']]
     */
    public static function swatches(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);
        $codes = [];
        foreach (Catalog::variants($product, $storeId) as $variant) {
            foreach ($variant['choice'] as $code => $option) {
                $codes[$option['value']] = $code;
            }
        }
        $result = [];
        foreach (static::swatchesOf(array_keys($codes), $storeId) as $id => $swatch) {
            $result[$codes[$id]][$id] = $swatch;
        }

        return $result;
    }

    /**
     * Swatches of any options, also for the filters of a category
     *
     * @param int[] $optionIds
     */
    public static function swatchesOf(array $optionIds, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);
        // the addresses of the pictures need the settings
        return Cache::batch(fn () => Cache::each("swatches.{$storeId}", $optionIds, fn ($missing) => static::readSwatches($missing, $storeId)));
    }

    private static function readSwatches(array $optionIds, int $storeId): array
    {
        $rows = static::table('eav_attribute_option_swatch')->whereIntegerInRaw('option_id', $optionIds)
            ->whereIn('store_id', [0, $storeId])->orderBy('store_id')->orderBy('option_id')->get();
        $result = [];
        foreach ($rows as $row) {
            if ((string) $row->value === '') {
                // nothing is set for this store, or the swatch is empty
                continue;
            }
            $result[$row->option_id] = match ((int) $row->type) {
                1 => ['type' => 'color', 'value' => $row->value],
                2 => ['type' => 'image', 'value' => Urls::media('attribute/swatch/'.ltrim($row->value, '/'), $storeId)],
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
    public static function gallery(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = static::productId($product);

        return static::galleries([$id], $store)[$id] ?? [];
    }

    /** @param int[] $ids @return array ID => the same as gallery(); a product without pictures is not here */
    public static function galleries(array $ids, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);

        return array_map(fn ($gallery) => $gallery->toArray(), array_filter(Gallery::ofProducts($ids, $storeId), fn ($gallery) => $gallery->isNotEmpty()));
    }

    /** "Related Products", see cards() for the fields */
    public static function related(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return static::linked($product, 'related', $group, $store);
    }

    /** "We found other products you might like!" */
    public static function upsell(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return static::linked($product, 'upsell', $group, $store);
    }

    /** For the page of the cart */
    public static function crosssell(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return static::linked($product, 'crosssell', $group, $store);
    }

    /** Customizable options: an engraving, the date of a ticket. See Options::of() */
    public static function options(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        return Options::of($product, $store);
    }

    /** Products inside a grouped product, with their usual quantities */
    public static function grouped(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        $id = static::productId($product);

        return static::groupedOf([$id], $group, static::storeId($store))[$id] ?? [];
    }

    private static function groupedOf(array $ids, int $group, int $storeId): array
    {
        if (! $children = Catalog::children($ids, 'grouped', $storeId)) {
            return [];
        }
        $links = static::links(array_keys($children), [3])
            ->leftJoin('catalog_product_link_attribute as qa', fn ($join) => $join
                ->on('qa.link_type_id', '=', 'l.link_type_id')->where('qa.product_link_attribute_code', 'qty'))
            ->leftJoin('catalog_product_link_attribute_decimal as q', fn ($join) => $join
                ->on('q.link_id', '=', 'l.link_id')->on('q.product_link_attribute_id', '=', 'qa.product_link_attribute_id'))
            ->get(['l.product_id', 'l.linked_product_id', 'q.value']);
        // its products can be hidden, they are shown on this page only
        $rows = static::visible(array_values(array_unique(array_merge(...array_values($children)))), [1, 2, 3, 4], $storeId)->get();
        $cards = array_column(static::toCards($rows, $group, $storeId), null, 'id');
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
    public static function attributes(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = static::productId($product);

        return static::attributesOf([$id], static::storeId($store))[$id];
    }

    /**
     * The attributes with "Comparable on Storefront", in their order
     *
     * @return array of ['code', 'label', 'is_html', 'values' => [ID of the product => text]]
     */
    public static function comparable(array $ids, int|string|null $store = null): array
    {
        return $ids ? static::attributeRows($ids, static::storeId($store), 'is_comparable') : [];
    }

    private static function attributesOf(array $ids, int $storeId): array
    {
        $result = array_fill_keys($ids, []);
        foreach (static::attributeRows($ids, $storeId, 'is_visible_on_front') as $row) {
            foreach ($row['values'] as $id => $value) {
                $result[$id][] = ['code' => $row['code'], 'label' => $row['label'], 'value' => $value];
            }
        }

        return $result;
    }

    /** @param string $flag the column that chooses the attributes. Those that no product has are left out */
    private static function attributeRows(array $ids, int $storeId, string $flag): array
    {
        $attributes = static::table('eav_attribute as a')->join('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where("c.{$flag}", 1)->orderBy('c.position')->orderBy('a.attribute_id')
            ->get(['a.attribute_id', 'a.attribute_code', 'a.frontend_input', 'c.is_html_allowed_on_front']);
        $read = Values::read(new CatalogProductEntity(), $ids, $attributes->pluck('attribute_code')->all(), $storeId);
        $labels = static::attributeLabels($attributes->pluck('attribute_id')->all(), $storeId);
        $optionIds = [];
        foreach ($attributes->whereIn('frontend_input', ['select', 'multiselect'])->pluck('attribute_code') as $code) {
            foreach (array_column($read, $code) as $value) {
                array_push($optionIds, ...array_filter(explode(',', (string) $value), 'ctype_digit'));
            }
        }
        $options = static::optionLabels($optionIds, $storeId);
        $rows = [];
        foreach ($attributes as $attribute) {
            $values = array_filter(array_map(fn ($row) => $row[$attribute->attribute_code], $read), fn ($value) => $value !== null && $value !== '');
            if ($values) {
                $rows[] = [
                    'code' => $attribute->attribute_code,
                    'label' => $labels[$attribute->attribute_id] ?? $attribute->attribute_code,
                    'is_html' => (bool) $attribute->is_html_allowed_on_front,
                    'values' => array_map(fn ($value) => static::attributeText($attribute->frontend_input, $value, $options), $values),
                ];
            }
        }

        return $rows;
    }

    private static function attributeText(?string $input, mixed $value, array $options): string
    {
        return match (true) {
            $input === 'boolean' => $value ? 'Yes' : 'No',
            in_array($input, ['select', 'multiselect'], true) => implode(', ', array_map(fn ($option) => $options[$option] ?? $option, explode(',', (string) $value))),
            default => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value,
        };
    }

    // for the other modules

    /** @param string[] $skus @return int[] in the same order, without those that the shop does not have */
    public static function idsOf(array $skus): array
    {
        $ids = static::table('catalog_product_entity')->whereIn('sku', $skus)->pluck('entity_id', 'sku')->all();

        return array_values(array_map('intval', array_intersect_key(array_replace(array_flip($skus), $ids), $ids)));
    }

    /** @return array ID of the attribute => its name in the store */
    public static function attributeLabels(array $ids, int $storeId): array
    {
        return array_map(fn ($one) => $one->label ?: $one->frontend_label, Cache::each("labels.{$storeId}", $ids, fn ($missing) => static::table('eav_attribute as a')
            ->leftJoin('eav_attribute_label as l', fn ($join) => $join->on('l.attribute_id', '=', 'a.attribute_id')->where('l.store_id', $storeId))
            ->whereIntegerInRaw('a.attribute_id', $missing)
            ->get(['a.attribute_id', 'a.frontend_label', 'l.value as label'])->keyBy('attribute_id')->all()));
    }

    /** @return array ID of the option => its name in the store */
    public static function optionLabels(array $ids, int $storeId): array
    {
        return array_filter(array_map(fn ($one) => $one->label, static::optionRows($ids, $storeId)), fn ($label) => $label !== null);
    }

    /** @return array ID of the option => its place in the list */
    public static function optionOrder(array $ids, int $storeId): array
    {
        return array_map(fn ($one) => (int) $one->sort_order, static::optionRows($ids, $storeId));
    }

    private static function optionRows(array $ids, int $storeId): array
    {
        return Cache::each("options.{$storeId}", $ids, fn ($missing) => static::table('eav_attribute_option as o')
            ->leftJoin('eav_attribute_option_value as v', fn ($join) => $join->on('v.option_id', '=', 'o.option_id')
                ->whereIntegerInRaw('v.store_id', [0, $storeId]))
            // the name for the store comes later and wins
            ->whereIntegerInRaw('o.option_id', $missing)->orderBy('v.store_id')
            ->get(['o.option_id', 'o.sort_order', 'v.value as label'])->keyBy('option_id')->all());
    }

    /** @return array ID => address of the main image, also for products that are not in the catalog alone; without one there is no key */
    public static function images(array $ids, int|string|null $store = null): array
    {
        return Cache::batch(fn () => static::mainImages($ids, static::storeId($store)));
    }

    private static function mainImages(array $ids, int $storeId): array
    {
        return CatalogProductEntity::forStore($storeId)->select(['entity_id'])->selectAttributes(['image', 'small_image'])
            ->whereIntegerInRaw('entity_id', $ids)->get()
            ->mapWithKeys(fn ($row) => [(int) $row->entity_id => static::image($row->small_image, $storeId) ?? static::image($row->image, $storeId)])
            ->filter()->all();
    }

    /**
     * The pictures and videos of the products: a card takes the second photo from here, and Laragento\Media\Gallery takes everything,
     * so they are read once
     *
     * @return array ID => list of ['file', 'label', 'video'] in their order, without the hidden ones
     */
    public static function media(array $ids, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);

        return Cache::each("media.{$storeId}", $ids, fn ($missing) => static::readMedia($missing, $storeId));
    }

    private static function readMedia(array $ids, int $storeId): array
    {
        $values = static::table('catalog_product_entity_media_gallery_value_to_entity as e')
            ->join('catalog_product_entity_media_gallery as g', 'g.value_id', '=', 'e.value_id')
            ->leftJoin('catalog_product_entity_media_gallery_value as v', fn ($join) => $join->on('v.value_id', '=', 'g.value_id')
                ->on('v.entity_id', '=', 'e.entity_id')->whereIntegerInRaw('v.store_id', [0, $storeId]))
            ->whereIntegerInRaw('e.entity_id', $ids)->where('g.disabled', 0)->orderBy('v.store_id')
            ->get(['e.entity_id', 'g.value_id', 'g.value', 'g.media_type', 'v.label', 'v.position', 'v.disabled']);
        $videoIds = $values->where('media_type', '!=', 'image')->pluck('value_id')->unique()->values();
        $videos = $videoIds->isNotEmpty() ? static::table('catalog_product_entity_media_gallery_value_video')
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
    public static function mainFiles(array $ids, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);

        return Cache::each("main_file.{$storeId}", $ids, fn ($missing) => CatalogProductEntity::forStore($storeId)
            ->select(['entity_id'])->selectAttributes(['image'])->whereIntegerInRaw('entity_id', $missing)->pluck('image', 'entity_id')->all());
    }

    /** Address of a photo; Magento writes "no_selection" when there is none */
    public static function image(?string $file, int|string|null $store = null): ?string
    {
        return $file === null || $file === '' || $file === 'no_selection'
            ? null : Urls::media('catalog/product/'.ltrim($file, '/'), $store);
    }

    // inside

    private static function visible(array $ids, array $visibility, int $storeId)
    {
        return CatalogProductEntity::forStore($storeId)
            ->select(['entity_id', 'sku', 'type_id', 'required_options'])->selectAttributes(['name', 'image', 'small_image'])
            ->whereIntegerInRaw('entity_id', $ids)
            ->whereAttribute('status', 1)->whereAttributeIn('visibility', $visibility)
            ->whereIn('entity_id', static::table('catalog_product_website')->select('product_id')
                ->where('website_id', static::websiteId($storeId)));
    }

    private static function toCards(Collection $rows, int $group, int $storeId, ?Fields $fields = null): array
    {
        return Cache::batch(fn () => static::withDetails($rows, $group, $storeId, $fields ?? Fields::of(null)));
    }

    /** A field that nobody needs is null */
    private static function withDetails(Collection $rows, int $group, int $storeId, Fields $fields): array
    {
        $ids = $rows->pluck('entity_id')->all();
        if (! $ids) {
            return [];
        }
        Cache::tag(...array_map(fn ($id) => "cat_p_{$id}", $ids));
        Cache::know('types', $rows->pluck('type_id', 'entity_id')->all());
        $prices = $fields->needs('price', 'is_from', 'old_price') ? static::prices($ids, $group, $storeId) : [];
        $sellable = $fields->needs('in_stock') ? array_flip(Stock::sellable($ids, $storeId)) : [];
        Cache::know("main_file.{$storeId}", $rows->pluck('image', 'entity_id')->all());
        $media = $fields->needs('second_image') ? static::media($ids, $storeId) : [];
        // the first photo that is not on the card already
        $second = fn ($row) => array_values(array_filter(array_column(array_filter($media[$row->entity_id] ?? [], fn ($one) => $one['video'] === null), 'file'),
            fn ($file) => ! in_array($file, [$row->small_image, $row->image], true)))[0] ?? null;
        $urls = $fields->needs('url') ? Urls::many('product', $ids, $storeId) : [];
        $ratings = $fields->needs('rating', 'reviews') ? Reviews::rows($ids, $storeId) : [];

        return $rows->map(fn ($row) => [
            'id' => $row->entity_id,
            'sku' => $row->sku,
            'type' => $row->type_id,
            'name' => $row->name,
            'url' => $urls[$row->entity_id] ?? null,
            'image' => static::image($row->small_image, $storeId) ?? static::image($row->image, $storeId),
            // another photo, for example to show it under the mouse
            'second_image' => static::image($second($row), $storeId),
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

    private static function linked(int|string|CatalogProductEntity $product, string $type, int $group, int|string|null $store): array
    {
        $id = static::productId($product);

        return static::linkedOf([$id], [$type], $group, static::storeId($store))[$type][$id] ?? [];
    }

    /** @return array type => [ID => cards]; all the products are read together */
    private static function linkedOf(array $ids, array $types, int $group, int $storeId): array
    {
        if (! $types) {
            return [];
        }
        $links = static::linkedIds($ids);
        $wanted = array_map(fn ($of) => array_merge([], ...array_values(array_intersect_key($of, array_flip(array_map(fn ($type) => self::LINKS[$type], $types))))), $links);
        $cards = array_column(static::cards(array_values(array_unique(array_merge([], ...array_values($wanted)))), $group, $storeId), null, 'id');
        if (! Settings::isOn('cataloginventory/options/show_out_of_stock', $storeId)) {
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
    private static function linkedIds(array $ids): array
    {
        return Cache::each('links', $ids, function ($missing) {
            $links = [];
            foreach (static::links($missing, array_values(self::LINKS))->get(['l.product_id', 'l.link_type_id', 'l.linked_product_id']) as $row) {
                $links[(int) $row->product_id][(int) $row->link_type_id][] = (int) $row->linked_product_id;
            }

            return $links;
        });
    }

    /** Products whose variants have different prices */
    private static function different(array $ids, int $group, int $storeId): array
    {
        $websiteId = static::websiteId($storeId);

        return Cache::each("different.{$websiteId}.{$group}", $ids, fn ($missing) => static::table('catalog_product_index_price')
            ->whereIntegerInRaw('entity_id', $missing)->where('customer_group_id', $group)
            ->where('website_id', $websiteId)->whereColumn('max_price', '>', 'min_price')->pluck('entity_id', 'entity_id')->all(), isLive: true);
    }

    private static function links(array $ids, array $types)
    {
        return static::table('catalog_product_link as l')
            ->leftJoin('catalog_product_link_attribute as pa', fn ($join) => $join
                ->on('pa.link_type_id', '=', 'l.link_type_id')->where('pa.product_link_attribute_code', 'position'))
            ->leftJoin('catalog_product_link_attribute_int as p', fn ($join) => $join
                ->on('p.link_id', '=', 'l.link_id')->on('p.product_link_attribute_id', '=', 'pa.product_link_attribute_id'))
            ->whereIntegerInRaw('l.product_id', $ids)->whereIn('l.link_type_id', $types)
            ->orderByRaw('COALESCE(p.value, 0)')->orderBy('l.link_id');
    }

    private static function oldPrice(?float $price, ?float $regular): ?float
    {
        return $price !== null && $regular !== null && $regular > $price + 0.0001 ? $regular : null;
    }
}
