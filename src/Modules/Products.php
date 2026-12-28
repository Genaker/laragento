<?php

namespace Laragento\Modules;

use Illuminate\Support\Collection;
use Laragento\Models\CatalogProductEntity;

/**
 * Everything for the page of a product. Every part is an array that is ready for JSON, so the page can load first and the
 * rest later:
 *
 * Products::get('MH01')             name, price, description, picture
 * Products::configurations('MH01')  sizes and colors with their prices, stock and pictures
 * Products::swatches('MH01')        colors and pictures of the options
 * Products::gallery('MH01')         all pictures and videos
 * Products::related('MH01')         other products, also upsell() and crosssell()
 */
class Products extends Module
{
    private const LINKS = ['related' => 1, 'upsell' => 4, 'crosssell' => 5];

    /** The main part of the page; null when a visitor cannot open it: switched off, hidden or of another website */
    public static function get(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): ?array
    {
        $storeId = static::storeId($store);
        try {
            $id = static::productId($product);
        } catch (ModuleException) {
            return null;
        }
        $row = static::visible([$id], [2, 3, 4], $storeId)
            ->selectAttributes(['description', 'short_description', 'meta_title', 'meta_description'])->first();
        if (! $row) {
            return null;
        }

        return static::toCards(new Collection([$row]), $group, $storeId)[0] + [
            'description' => Content::html($row->description, $storeId),
            'short_description' => Content::html($row->short_description, $storeId),
            'meta_title' => $row->meta_title ?: $row->name,
            'meta_description' => $row->meta_description,
            'tiers' => in_array($row->type_id, ['simple', 'virtual', 'downloadable'], true)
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
     * @return array of ['id', 'sku', 'type', 'name', 'url', 'image', 'price', 'old_price', 'in_stock', 'rating', 'reviews']
     */
    public static function cards(array $ids, int $group = 0, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);
        $order = array_flip(array_values($ids));
        $rows = $ids ? static::visible($ids, [2, 3, 4], $storeId)->get()->sortBy(fn ($row) => $order[$row->entity_id])->values() : new Collection;

        return static::toCards($rows, $group, $storeId);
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
        $id = static::productId($product);
        $ids = array_values(array_unique([$id, ...array_merge([], ...array_values(static::linkedIds($id)))]));
        Prices::many($ids, $group, 1, $storeId);
        Prices::regular($ids, $storeId);
        Stock::sellable($ids);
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
     * @param string[] $parts gallery, configurations, swatches; these are the new keys, see the methods with the same names
     */
    public static function load(array $items, array $parts, int $group = 0, int|string|null $store = null): array
    {
        if ($unknown = array_diff($parts, ['gallery', 'configurations', 'swatches'])) {
            throw new ModuleException('Nothing to load with the name "'.reset($unknown).'"');
        }
        $storeId = static::storeId($store);

        return Cache::batch(function () use ($items, $parts, $group, $storeId) {
            $ids = array_map('intval', array_column($items, 'id'));
            // here everything is read at once, and then every product takes its own part of it
            static::types($ids);
            if (in_array('gallery', $parts, true)) {
                static::galleries($ids, $storeId);
            }
            if (array_intersect(['configurations', 'swatches'], $parts)) {
                $variants = array_merge([], ...Catalog::variantsOf($ids, $storeId));
                $options = array_merge([], ...array_map(fn ($one) => array_values($one['choice']), $variants));
            }
            if (in_array('configurations', $parts, true)) {
                $inside = array_column($variants, 'id');
                static::variantRows($inside, $storeId);
                Prices::many($inside, $group, 1, $storeId);
                Stock::sellable($inside);
                static::attributeLabels(array_column($options, 'attribute'), $storeId);
                static::optionRows(array_column($options, 'value'), $storeId);
            }
            if (in_array('swatches', $parts, true)) {
                static::swatchesOf(array_column($options, 'value'), $storeId);
            }
            foreach ($items as &$item) {
                foreach ($parts as $part) {
                    $item[$part] = match ($part) {
                        'gallery' => static::gallery((int) $item['id'], $storeId),
                        'configurations' => static::configurations((int) $item['id'], $group, $storeId),
                        'swatches' => static::swatches((int) $item['id'], $storeId),
                    };
                }
            }

            return $items;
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
        $sellable = array_flip(Stock::sellable($ids));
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
        return Cache::each("variant.{$storeId}", $ids, fn ($missing) => CatalogProductEntity::forStore($storeId)
            ->select(['entity_id', 'sku'])->selectAttributes(['image'])
            ->whereIntegerInRaw('entity_id', $missing)->get()->keyBy('entity_id')->all());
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

        return Cache::batch(function () use ($ids, $storeId) {
            $main = static::mainFiles($ids, $storeId);

            $galleries = [];
            foreach (static::media($ids, $storeId) as $id => $pictures) {
                $galleries[$id] = array_map(fn ($one) => [
                    'image' => static::image($one['file'], $storeId),
                    'label' => $one['label'],
                    'is_main' => $one['file'] === ($main[$id] ?? null),
                    'video' => $one['video'],
                ], $pictures);
            }

            return $galleries;
        });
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

    /** Products inside a grouped product, with their usual quantities */
    public static function grouped(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        $id = static::productId($product);
        $storeId = static::storeId($store);
        $inside = Catalog::children([$id], 'grouped', $storeId)[$id] ?? [];
        $links = static::links($id, [3])->whereIn('l.linked_product_id', $inside)
            ->leftJoin('catalog_product_link_attribute as qa', fn ($join) => $join
                ->on('qa.link_type_id', '=', 'l.link_type_id')->where('qa.product_link_attribute_code', 'qty'))
            ->leftJoin('catalog_product_link_attribute_decimal as q', fn ($join) => $join
                ->on('q.link_id', '=', 'l.link_id')->on('q.product_link_attribute_id', '=', 'qa.product_link_attribute_id'))
            ->pluck('q.value', 'l.linked_product_id');
        // its products can be hidden, they are shown on this page only
        $rows = static::visible($links->keys()->all(), [1, 2, 3, 4], $storeId)->get()
            ->sortBy(fn ($row) => $links->keys()->search($row->entity_id))->values();

        return array_map(
            fn ($card) => $card + ['qty' => (float) $links[$card['id']]],
            static::toCards($rows, $group, $storeId)
        );
    }

    /**
     * The table "More Information"
     *
     * @return array of ['code', 'label', 'value']
     */
    public static function attributes(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = static::productId($product);
        $storeId = static::storeId($store);
        $attributes = static::table('eav_attribute as a')->join('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where('c.is_visible_on_front', 1)->orderBy('c.position')->orderBy('a.attribute_id')
            ->get(['a.attribute_id', 'a.attribute_code', 'a.frontend_input']);
        $row = CatalogProductEntity::forStore($storeId)->select('entity_id')
            ->selectAttributes($attributes->pluck('attribute_code')->all())->findOrFail($id);
        $labels = static::attributeLabels($attributes->pluck('attribute_id')->all(), $storeId);
        $optionIds = [];
        foreach ($attributes->whereIn('frontend_input', ['select', 'multiselect']) as $attribute) {
            array_push($optionIds, ...array_filter(explode(',', (string) $row->{$attribute->attribute_code}), 'ctype_digit'));
        }
        $options = static::optionLabels($optionIds, $storeId);
        $result = [];
        foreach ($attributes as $attribute) {
            $value = $row->{$attribute->attribute_code};
            if ($value === null || $value === '') {
                continue;
            }
            $result[] = [
                'code' => $attribute->attribute_code,
                'label' => $labels[$attribute->attribute_id] ?? $attribute->attribute_code,
                'value' => match (true) {
                    $attribute->frontend_input === 'boolean' => $value ? 'Yes' : 'No',
                    in_array($attribute->frontend_input, ['select', 'multiselect'], true) => implode(
                        ', ', array_map(fn ($option) => $options[$option] ?? $option, explode(',', (string) $value))
                    ),
                    default => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value,
                },
            ];
        }

        return $result;
    }

    // for the other modules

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

    // inside

    /**
     * The pictures and videos of the products: a card takes the second photo from here, and gallery() takes everything,
     * so they are read once
     *
     * @return array ID => list of ['file', 'label', 'video'] in their order, without the hidden ones
     */
    private static function media(array $ids, int $storeId): array
    {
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
    private static function mainFiles(array $ids, int $storeId): array
    {
        return Cache::each("main_file.{$storeId}", $ids, fn ($missing) => CatalogProductEntity::forStore($storeId)
            ->select(['entity_id'])->selectAttributes(['image'])->whereIntegerInRaw('entity_id', $missing)->pluck('image', 'entity_id')->all());
    }

    private static function visible(array $ids, array $visibility, int $storeId)
    {
        return CatalogProductEntity::forStore($storeId)
            ->select(['entity_id', 'sku', 'type_id'])->selectAttributes(['name', 'image', 'small_image'])
            ->whereIntegerInRaw('entity_id', $ids)
            ->whereAttribute('status', 1)->whereAttributeIn('visibility', $visibility)
            ->whereIn('entity_id', static::table('catalog_product_website')->select('product_id')
                ->where('website_id', static::websiteId($storeId)));
    }

    private static function toCards(Collection $rows, int $group, int $storeId): array
    {
        return Cache::batch(fn () => static::withDetails($rows, $group, $storeId));
    }

    private static function withDetails(Collection $rows, int $group, int $storeId): array
    {
        $ids = $rows->pluck('entity_id')->all();
        if (! $ids) {
            return [];
        }
        Cache::tag(...array_map(fn ($id) => "cat_p_{$id}", $ids));
        Cache::know('types', $rows->pluck('type_id', 'entity_id')->all());
        $prices = Prices::many($ids, $group, 1, $storeId);
        $regular = Prices::regular($ids, $storeId);
        $sellable = array_flip(Stock::sellable($ids));
        $different = static::different($ids, $group, $storeId);
        Cache::know("main_file.{$storeId}", $rows->pluck('image', 'entity_id')->all());
        $media = static::media($ids, $storeId);
        // the first photo that is not on the card already
        $second = fn ($row) => array_values(array_filter(array_column(array_filter($media[$row->entity_id] ?? [], fn ($one) => $one['video'] === null), 'file'),
            fn ($file) => ! in_array($file, [$row->small_image, $row->image], true)))[0] ?? null;
        $urls = Urls::many('product', $ids, $storeId);
        $ratings = Reviews::rows($ids, $storeId);

        return $rows->map(fn ($row) => [
            'id' => $row->entity_id,
            'sku' => $row->sku,
            'type' => $row->type_id,
            'name' => $row->name,
            'url' => $urls[$row->entity_id] ?? null,
            'image' => static::image($row->small_image, $storeId) ?? static::image($row->image, $storeId),
            // another photo, for example to show it under the mouse
            'second_image' => static::image($second($row), $storeId),
            'price' => $prices[$row->entity_id] ?? null,
            // do the variants of the product have different prices? Then the price is "from"
            'is_from' => isset($different[$row->entity_id]),
            'old_price' => static::oldPrice($prices[$row->entity_id] ?? null, $regular[$row->entity_id] ?? null),
            'in_stock' => isset($sellable[$row->entity_id]),
            // from 0 to 100
            'rating' => isset($ratings[$row->entity_id]) ? (int) $ratings[$row->entity_id]->rating_summary : null,
            'reviews' => (int) ($ratings[$row->entity_id]->reviews_count ?? 0),
        ])->all();
    }

    private static function linked(int|string|CatalogProductEntity $product, string $type, int $group, int|string|null $store): array
    {
        $storeId = static::storeId($store);
        $ids = static::linkedIds(static::productId($product))[self::LINKS[$type]] ?? [];
        $cards = static::cards($ids, $group, $storeId);

        return Settings::isOn('cataloginventory/options/show_out_of_stock', $storeId)
            ? $cards : array_values(array_filter($cards, fn ($card) => $card['in_stock']));
    }

    /** @return array type of the link => IDs; the three lists are read together */
    private static function linkedIds(int $id): array
    {
        return Cache::each("links.{$id}", array_values(self::LINKS), fn ($types) => static::links($id, $types)
            ->get(['l.link_type_id', 'l.linked_product_id'])->groupBy('link_type_id')
            ->map(fn ($rows) => $rows->pluck('linked_product_id')->map(fn ($linked) => (int) $linked)->all())->all());
    }

    /** Products whose variants have different prices */
    private static function different(array $ids, int $group, int $storeId): array
    {
        $websiteId = static::websiteId($storeId);

        return Cache::each("different.{$websiteId}.{$group}", $ids, fn ($missing) => static::table('catalog_product_index_price')
            ->whereIntegerInRaw('entity_id', $missing)->where('customer_group_id', $group)
            ->where('website_id', $websiteId)->whereColumn('max_price', '>', 'min_price')->pluck('entity_id', 'entity_id')->all(), isLive: true);
    }

    private static function links(int $id, array $types)
    {
        return static::table('catalog_product_link as l')
            ->leftJoin('catalog_product_link_attribute as pa', fn ($join) => $join
                ->on('pa.link_type_id', '=', 'l.link_type_id')->where('pa.product_link_attribute_code', 'position'))
            ->leftJoin('catalog_product_link_attribute_int as p', fn ($join) => $join
                ->on('p.link_id', '=', 'l.link_id')->on('p.product_link_attribute_id', '=', 'pa.product_link_attribute_id'))
            ->where('l.product_id', $id)->whereIn('l.link_type_id', $types)
            ->orderByRaw('COALESCE(p.value, 0)')->orderBy('l.link_id');
    }

    private static function oldPrice(?float $price, ?float $regular): ?float
    {
        return $price !== null && $regular !== null && $regular > $price + 0.0001 ? $regular : null;
    }

    private static function image(?string $file, int $storeId): ?string
    {
        return $file === null || $file === '' || $file === 'no_selection'
            ? null : Urls::media('catalog/product/'.ltrim($file, '/'), $storeId);
    }
}
