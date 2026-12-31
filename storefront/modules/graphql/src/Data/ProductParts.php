<?php

namespace Laragento\GraphQl\Data;

use Laragento\Modules\Module;
use Laragento\Modules\Settings;
use Laragento\Modules\Urls;

/** What a product is made of and the modules of the library do not read: pictures, what is chosen in it, what is inside it, prices for a quantity */
class ProductParts extends Module
{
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
        $website = $this->websiteId($storeId);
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
            ->where('website_id', $this->websiteId($storeId))->pluck('max_price', 'entity_id')->map(fn ($price) => (float) $price)->all() : [];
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
}
