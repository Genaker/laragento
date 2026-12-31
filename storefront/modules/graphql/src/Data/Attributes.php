<?php

namespace Laragento\GraphQl\Data;

use Laragento\Modules\Cache;
use Laragento\Modules\Module;
use Laragento\Modules\Products;

/** The attributes of the shop: they are fields, filters and sorts of the schema */
class Attributes extends Module
{
    private const FLAGS = [
        'is_comparable', 'is_filterable', 'is_filterable_in_search', 'is_html_allowed_on_front', 'is_searchable', 'is_used_for_price_rules', 'is_used_for_promo_rules',
        'is_visible_in_advanced_search', 'is_visible_on_front', 'is_wysiwyg_enabled', 'used_in_product_listing',
    ];

    /**
     * @param  string  $entity  catalog_product, catalog_category, customer or customer_address
     * @return array<string, array> code => what is known about it
     */
    public function all(string $entity): array
    {
        return Cache::make()->remember(Cache::DATA, "graphql.attributes.{$entity}", fn () => $this->table('eav_attribute as a')
            ->join('eav_entity_type as t', 't.entity_type_id', '=', 'a.entity_type_id')->leftJoin('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where('t.entity_type_code', $entity)->orderBy('a.attribute_id')->get(['a.*', ...array_map(fn ($flag) => "c.{$flag}", self::FLAGS),
                'c.used_for_sort_by', 'c.position', 'c.apply_to', 'c.is_visible', ...($this->hasSwatches() ? ['c.additional_data'] : [])])
            ->mapWithKeys(fn ($row) => [$row->attribute_code => [
                'id' => (int) $row->attribute_id, 'code' => $row->attribute_code, 'backend' => $row->backend_type, 'input' => $row->frontend_input, 'label' => $row->frontend_label,
                'source' => $row->source_model, 'class' => $row->frontend_class, 'default' => $row->default_value, 'is_required' => (bool) $row->is_required,
                'is_unique' => (bool) $row->is_unique, 'is_own' => (bool) $row->is_user_defined, 'is_sorted' => (bool) $row->used_for_sort_by, 'position' => (int) $row->position,
                'is_visible' => (bool) $row->is_visible, 'apply_to' => array_filter(explode(',', (string) $row->apply_to)),
                'more' => json_decode((string) ($row->additional_data ?? ''), true) ?: [],
            ] + array_combine(self::FLAGS, array_map(fn ($flag) => (int) $row->{$flag}, self::FLAGS))])->all(), ['eav']);
    }

    public function entity(int $type): string
    {
        return (string) $this->table('eav_entity_type')->where('entity_type_id', $type)->value('entity_type_code');
    }

    private function hasSwatches(): bool
    {
        return Cache::make()->once('graphql.has_swatches', fn () => $this->db()->getSchemaBuilder()->hasColumn('catalog_eav_attribute', 'additional_data'));
    }

    /** The fields that the schema gets from the attributes. @return array<string, string> name of the type => its fields */
    public function fields(): array
    {
        $fields = $filters = $sorts = [];
        foreach ($this->all('catalog_product') as $code => $one) {
            $isShown = $one['is_comparable'] || $one['is_filterable'] || $one['is_filterable_in_search'] || $one['is_visible_on_front'] || $one['used_in_product_listing'] || $one['is_sorted'];
            // "cost" is the secret of the shop
            if ($one['is_own'] && $isShown && $code !== 'cost' && preg_match('/^[_A-Za-z]\w*$/', $code)) {
                $fields[] = "{$code}: ".(['int' => 'Int', 'decimal' => 'Float'][$one['backend']] ?? 'String');
            }
            $isFilter = in_array($one['input'], ['select', 'multiselect', 'boolean'], true);
            if ($one['is_filterable'] || $one['is_filterable_in_search'] || $one['is_searchable'] && $one['is_visible_in_advanced_search']) {
                $filters[] = "{$code}: ".match (true) {
                    $code === 'sku', $isFilter => 'FilterEqualTypeInput',
                    in_array($one['input'], ['price', 'date'], true) => 'FilterRangeTypeInput',
                    default => 'FilterMatchTypeInput',
                };
            }
            if ($one['is_searchable'] && $one['is_sorted']) {
                $sorts[] = "{$code}: SortEnum";
            }
        }

        return array_filter(array_map(fn ($list) => implode("\n", $list), [
            'ProductInterface' => $fields, 'ProductAttributeFilterInput' => $filters, 'ProductAttributeSortInput' => $sorts,
        ]));
    }

    /**
     * What can be chosen in an attribute, in the order of the admin panel
     *
     * @return array<int|string, string> value => text; nothing for a list that only the code of Magento knows
     */
    public function options(array $attribute, int $storeId): array
    {
        if ($attribute['input'] === 'boolean') {
            return [1 => 'Yes', 0 => 'No'];
        }
        if ($attribute['code'] === 'status') {
            return [1 => 'Enabled', 2 => 'Disabled'];
        }
        if ($attribute['code'] === 'visibility') {
            return [1 => 'Not Visible Individually', 2 => 'Catalog', 3 => 'Search', 4 => 'Catalog, Search'];
        }
        if (! in_array($attribute['input'], ['select', 'multiselect'], true)) {
            return [];
        }

        return Cache::make()->remember(Cache::DATA, "graphql.options.{$attribute['id']}.{$storeId}", function () use ($attribute, $storeId) {
            $places = $this->table('eav_attribute_option')->where('attribute_id', $attribute['id'])->orderBy('sort_order')->orderBy('option_id')->pluck('sort_order', 'option_id')->all();
            $labels = Products::make()->optionLabels(array_keys($places), $storeId);
            uksort($places, fn ($a, $b) => [$places[$a], $labels[$a] ?? ''] <=> [$places[$b], $labels[$b] ?? '']);

            return array_replace(array_intersect_key($places, $labels), $labels);
        }, ['eav']);
    }
}
