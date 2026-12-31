<?php

namespace Laragento\GraphQl\Data;

use Laragento\GraphQl\Uid;
use Laragento\Modules\Catalog;
use Laragento\Modules\Prices;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Settings;
use Laragento\Modules\Stock;
use Laragento\Modules\Urls;

class Product extends Node
{
    private const TYPES = [
        'configurable' => 'ConfigurableProduct', 'grouped' => 'GroupedProduct', 'bundle' => 'BundleProduct', 'virtual' => 'VirtualProduct', 'downloadable' => 'DownloadableProduct',
    ];

    public function type(): string
    {
        return self::TYPES[$this->value('type_id')] ?? 'SimpleProduct';
    }

    protected function read(string $name): mixed
    {
        return match ($name) {
            'id' => $this->id,
            'uid' => Uid::of($this->id),
            'url_suffix' => Settings::make()->get('catalog/seo/product_url_suffix', '.html', $this->store()),
            'canonical_url' => Settings::make()->isOn('catalog/seo/product_canonical_tag', $this->store()) ? $this->address() : null,
            'relative_url' => $this->address(),
            'redirect_code' => 0,
            'type' => 'PRODUCT',
            // the attribute is not filled since Magento 2.0
            'url_path' => null,
            'new_from_date' => $this->value('news_from_date'),
            'new_to_date' => $this->value('news_to_date'),
            'special_price' => $this->specialPrice(),
            'stock_status' => $this->isInStock() ? 'IN_STOCK' : 'OUT_OF_STOCK',
            'only_x_left_in_stock' => $this->left(),
            'rating_summary' => (float) ($this->reviews()->rating_summary ?? 0),
            'review_count' => (int) ($this->reviews()->reviews_count ?? 0),
            'dynamic_price', 'dynamic_sku', 'dynamic_weight' => ! (int) $this->value(substr($name, 8).'_type'),
            'price_view' => $this->value('price_view') ? 'AS_LOW_AS' : 'PRICE_RANGE',
            'ship_bundle_items' => $this->value('shipment_type') ? 'SEPARATELY' : 'TOGETHER',
            'links_purchased_separately' => (int) $this->value('links_purchased_separately'),
            'downloadable_product_links' => $this->downloads('link'),
            'downloadable_product_samples' => $this->downloads('sample'),
            'gift_message_available' => $this->isForGifts(),
            'url_rewrites' => $this->part('rewrites', fn (array $ids) => Rewrites::make()->rewrites($ids, $this->store())) ?? [],
            default => $this->value($name),
        };
    }

    public function isInStock(): bool
    {
        return (bool) $this->part('stock', fn (array $ids) => array_fill_keys(Stock::make()->sellable($ids, $this->store()), true));
    }

    /** @return array{min: ?float, max: ?float, min_regular: ?float, max_regular: ?float} in the base currency */
    public function prices(): array
    {
        return $this->part('prices', function (array $ids) {
            $variants = Catalog::make()->children($ids, 'configurable', $this->store());
            $inside = array_merge([], ...array_values($variants));
            $group = $this->set->context->group();
            $final = Prices::make()->many([...$ids, ...$inside], $group, 1, $this->store());
            $regular = Prices::make()->regular([...$ids, ...$inside], $this->store());
            $forSale = array_flip($inside ? Stock::make()->sellable($inside, $this->store()) : []);
            $dearest = ProductParts::make()->dearest(array_values(array_filter($ids, fn ($id) => $this->set->value($id, 'type_id') === 'bundle')), $group, $this->store());
            $found = [];
            foreach ($ids as $id) {
                // what is sold out does not make "from" and "to", when there is something else
                $of = isset($variants[$id]) ? (array_filter($variants[$id], fn ($one) => isset($forSale[$one])) ?: $variants[$id]) : [$id];
                $prices = array_intersect_key($final, array_flip($of)) ?: [null];
                $usual = array_intersect_key($regular, array_flip($of)) ?: [null];
                $found[$id] = ['min' => min($prices), 'max' => max($prices), 'min_regular' => min($usual), 'max_regular' => max($usual)];
                if (isset($dearest[$id])) {
                    // the special price of a bundle is a percentage, the same one for all its choices
                    $found[$id]['max_regular'] = $dearest[$id] * ($found[$id]['min'] > 0 ? max(1, $found[$id]['min_regular'] / $found[$id]['min']) : 1);
                    $found[$id]['max'] = $dearest[$id];
                }
            }

            return $found;
        });
    }

    /** Without the sold out ones when the shop does not show them. @return array of ['id' => ID of the simple product, 'choice' => [code => ['attribute', 'value', 'label']]] */
    public function variants(): array
    {
        return $this->part('variants', function (array $ids) {
            $variants = Catalog::make()->variantsOf($ids, $this->store());

            return Settings::make()->isOn('cataloginventory/options/show_out_of_stock', $this->store()) ? $variants : array_map(array_values(...), $this->forSale($variants));
        }) ?? [];
    }

    /** @return array the variants that can be bought, with the same keys as in variants() */
    public function variantsForSale(): array
    {
        return $this->part('for_sale', fn (array $ids) => $this->forSale(array_combine($ids, array_map(fn ($id) => $this->set->one($id)->variants(), $ids))));
    }

    private function forSale(array $variants): array
    {
        $forSale = array_flip(Stock::make()->sellable(array_column(array_merge([], ...array_values($variants)), 'id'), $this->store()));

        return array_map(fn ($inside) => array_filter($inside, fn ($one) => isset($forSale[$one['id']])), $variants);
    }

    /** What a variant is chosen by. @return array of ['id', 'attribute', 'code', 'position', 'use_default'] */
    public function superAttributes(): array
    {
        return $this->part('super', function (array $ids) {
            $found = ProductParts::make()->superAttributes($ids);
            $attributes = array_values(array_unique(array_column(array_merge([], ...array_values($found)), 'attribute')));
            sort($attributes);
            // the names and the swatches of the options are not asked for every product again
            foreach ($attributes ? array_unique([0, $this->store()]) : [] as $store) {
                Products::make()->keepOptions($attributes, $store);
            }

            return $found;
        }) ?? [];
    }

    /** @return array of ['id', 'file', 'label', 'video', 'position'] without the hidden ones */
    public function media(): array
    {
        return $this->part('media', fn (array $ids) => ProductParts::make()->media($ids, $this->store())) ?? [];
    }

    public function picture(?string $file): ?string
    {
        return Products::make()->image($file, $this->store()) ?? ProductParts::make()->placeholder($this->store());
    }

    private function downloads(string $type): array
    {
        $page = $type === 'link' ? 'linkSample/link_id' : 'sample/sample_id';

        return array_map(fn ($one) => [
            'uid' => Uid::of('downloadable', $one['id']), 'price' => $this->set->context->convert($one['price']),
            'sample_url' => $one['has_sample'] ? $this->set->context->address("downloadable/download/{$page}/{$one['id']}/") : null,
        ] + $one, $this->part($type, fn (array $ids) => ProductParts::make()->downloads($type, $ids, $this->store())) ?? []);
    }

    private function isForGifts(): bool
    {
        $own = $this->value('gift_message_available');

        // 2 and nothing are "Use Config Settings"
        return ! in_array($this->value('type_id'), ['virtual', 'downloadable'], true)
            && (in_array($own, [null, '', 2, '2'], true) ? Settings::make()->isOn('sales/gift_options/allow_items', $this->store()) : (bool) $own);
    }

    /** @return object|null reviews_count, rating_summary */
    public function reviews(): ?object
    {
        return Settings::make()->isOn('catalog/review/active', $this->store())
            ? $this->part('reviews', fn (array $ids) => Reviews::make()->rows($ids, $this->store())) : null;
    }

    private function address(): ?string
    {
        return $this->part('url', fn (array $ids) => Urls::make()->many('product', $ids, $this->store()));
    }

    /** Only while it is valid */
    private function specialPrice(): ?float
    {
        $price = $this->value('special_price');
        $today = Settings::make()->now($this->store())->format('Y-m-d');
        $from = substr((string) $this->value('special_from_date'), 0, 10);
        $to = substr((string) $this->value('special_to_date'), 0, 10);

        return $price && ($from === '' || $from <= $today) && ($to === '' || $to >= $today) ? $this->set->context->convert($price) : null;
    }

    /** Only when there are few of them: Stores > Configuration > Inventory > Only X left Threshold */
    private function left(): ?float
    {
        $few = (float) Settings::make()->get('cataloginventory/options/stock_threshold_qty', 0, $this->store());
        if ($few === 0.0) {
            return null;
        }
        $left = $this->part('left', fn (array $ids) => array_map(fn ($one) => $one['qty'], Stock::make()->many($ids, $this->store())));

        return $left !== null && $left <= $few ? $left : null;
    }

    private function store(): int
    {
        return $this->set->context->store();
    }
}
