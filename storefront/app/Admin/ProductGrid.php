<?php

namespace App\Admin;

use Illuminate\Database\Query\Builder;
use Laragento\Eav\Attribute;
use Laragento\Eav\Values;
use Laragento\Models\CatalogProductEntity;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;

/** All products with the values for all stores, also those that a visitor cannot see */
class ProductGrid extends Grid
{
    private const TYPES = ['simple' => 'Simple', 'configurable' => 'Configurable', 'virtual' => 'Virtual', 'grouped' => 'Grouped', 'bundle' => 'Bundle', 'downloadable' => 'Downloadable'];

    private const LISTS = ['select', 'multiselect', 'boolean'];

    public function title(): string
    {
        return __('Products');
    }

    public function resource(): string
    {
        return 'Magento_Catalog::products';
    }

    protected function describe(): array
    {
        return [
            'entity_id' => ['label' => 'ID', 'type' => 'number', 'filter_index' => 'e.entity_id'],
            'thumbnail' => ['label' => __('Thumbnail'), 'type' => 'picture', 'filter' => false, 'sortable' => false],
            'sku' => ['label' => 'SKU', 'filter_index' => 'e.sku'],
            'name' => ['label' => __('Name'), 'filter_index' => 'name.value'],
            'type_id' => ['label' => __('Type'), 'element' => 'multiselect', 'filter_index' => 'e.type_id', 'options' => array_map(__(...), self::TYPES)],
            'price' => ['label' => __('Price'), 'type' => 'price', 'filter_index' => 'price.value'],
            'qty' => ['label' => __('Qty'), 'type' => 'number', 'filter_index' => 'stock.qty'],
            'status' => ['label' => __('Status'), 'element' => 'select', 'filter_index' => 'status.value', 'tones' => [1 => 'good', 2 => 'gray'], 'options' => [1 => __('Enabled'), 2 => __('Disabled')]],
            'visibility' => ['label' => __('Visibility'), 'element' => 'multiselect', 'filter_index' => 'visibility.value',
                'options' => [1 => __('Not visible individually'), 2 => __('Catalog'), 3 => __('Search'), 4 => __('Catalog, Search')]],
        ];
    }

    protected function query(): Builder
    {
        $query = $this->db()->table('catalog_product_entity as e')
            ->leftJoin('cataloginventory_stock_item as stock', fn ($join) => $join->on('stock.product_id', '=', 'e.entity_id')->where('stock.stock_id', 1))
            ->select(['e.entity_id', 'e.sku', 'e.type_id', 'stock.qty']);
        foreach (['name', 'thumbnail', 'price', 'status', 'visibility'] as $code) {
            $attribute = Attribute::find(new CatalogProductEntity, $code);
            $query->leftJoin("{$attribute->table} as {$code}", fn ($join) => $join->on("{$code}.entity_id", '=', 'e.entity_id')
                ->where("{$code}.attribute_id", $attribute->id)->where("{$code}.store_id", 0))->addSelect("{$code}.value as {$code}");
        }

        return $query;
    }

    public function find(int $id): ?array
    {
        $row = $this->query()->where('e.entity_id', $id)->first();

        return $row ? [
            'title' => $this->format()->text($row->name ?: $row->sku), 'product' => $this->cells((array) $row), 'tone' => $this->fields()['status']['tones'][$row->status] ?? 'gray',
            'pictures' => array_values(array_filter(array_map(fn ($one) => Products::make()->image($one['file']), Products::make()->media([$id])[$id] ?? []))),
            'attributes' => $this->attributes($id),
            'categories' => $this->categories($id),
            'sources' => Stock::make()->sources([$id])[$id] ?? [],
        ] : null;
    }

    /** @return array of ['label', 'value'] of the attributes that have a value */
    protected function attributes(int $id): array
    {
        $rows = $this->db()->table('eav_attribute as a')->join('eav_entity_attribute as s', 's.attribute_id', '=', 'a.attribute_id')
            ->join('catalog_product_entity as e', 'e.attribute_set_id', '=', 's.attribute_set_id')->where('e.entity_id', $id)
            ->whereIn('a.backend_type', ['varchar', 'int', 'text', 'decimal', 'datetime'])->whereNotNull('a.frontend_label')
            ->whereNotIn('a.frontend_input', ['media_image', 'gallery'])
            // they are in the columns of the table
            ->whereNotIn('a.attribute_code', array_keys($this->fields()))->orderBy('s.attribute_group_id')->orderBy('s.sort_order')
            ->get(['a.attribute_code', 'a.frontend_label', 'a.frontend_input', 'a.source_model'])->keyBy('attribute_code');
        $values = array_filter(Values::read(new CatalogProductEntity, [$id], $rows->keys()->all())[$id], fn ($value) => $value !== null && $value !== '');
        // the values of a list are in the database, or in a class of Magento: of those only Yes and No and the taxes are known here
        $source = fn (string $code) => in_array($rows[$code]->frontend_input, self::LISTS, true) ? class_basename($rows[$code]->source_model ?: 'Table') : '';
        $values = array_filter($values, fn ($value, $code) => in_array($source($code), ['', 'Table', 'Boolean', 'Product'], true) || ! is_numeric($value), ARRAY_FILTER_USE_BOTH);
        $ids = fn (mixed $value) => array_map('intval', explode(',', (string) $value));
        $lists = array_filter($values, fn ($code) => $source($code) === 'Table', ARRAY_FILTER_USE_KEY);
        $labels = $lists ? Products::make()->optionLabels(array_values(array_unique(array_merge(...array_map($ids, array_values($lists))))), 0) : [];

        return array_map(fn ($code, $value) => [
            'label' => $rows[$code]->frontend_label,
            'value' => match (true) {
                $source($code) === 'Boolean' => $value ? __('Yes') : __('No'),
                $source($code) === 'Table' => implode(', ', array_map(fn ($one) => $labels[$one] ?? $one, $ids($value))),
                $code === 'tax_class_id' => $this->db()->table('tax_class')->where('class_id', $value)->value('class_name') ?? __('None'),
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                default => (string) $value,
            },
        ], array_keys($values), $values);
    }

    /** @return string[] */
    protected function categories(int $id): array
    {
        $name = $this->db()->table('eav_attribute as a')->join('eav_entity_type as t', 't.entity_type_id', '=', 'a.entity_type_id')
            ->where('t.entity_type_code', 'catalog_category')->where('a.attribute_code', 'name')->value('a.attribute_id');

        return $this->db()->table('catalog_category_product as p')->join('catalog_category_entity_varchar as n', 'n.entity_id', '=', 'p.category_id')
            ->where('p.product_id', $id)->where('n.attribute_id', $name)->where('n.store_id', 0)->orderBy('p.category_id')->pluck('n.value')->all();
    }
}
