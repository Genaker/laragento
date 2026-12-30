<?php

namespace Laragento\B2B;

/** All variants of a configurable product as a table, such as sizes and colors, with a field for the quantity in every cell */
class Matrix
{
    /**
     * The attribute with fewer options makes the columns, so the table fits a phone; all the others make the rows
     *
     * @param  array  $choice  'attributes' and 'variants', see App\Choices
     * @return array{columns: array<int, string>, rows: array<string, array{label: string, cells: array<int, array>}>}
     */
    public function of(array $choice): array
    {
        $attributes = array_column($choice['attributes'], null, 'code');
        uasort($attributes, fn ($a, $b) => count($a['options']) <=> count($b['options']));
        $across = count($attributes) > 1 ? array_key_first($attributes) : null;
        $labels = array_map(fn ($attribute) => array_column($attribute['options'], 'label', 'id'), $attributes);
        $down = array_diff_key($labels, [$across => 1]);
        $rows = [];
        foreach ($choice['variants'] as $variant) {
            $names = array_map(fn ($code) => $down[$code][$variant['options'][$code] ?? 0] ?? '', array_keys($down));
            $order = array_map(fn ($code) => sprintf('%04d', array_search($variant['options'][$code] ?? 0, array_keys($down[$code]))), array_keys($down));
            $rows[implode('-', $order)] ??= ['label' => implode(', ', $names), 'cells' => []];
            $rows[implode('-', $order)]['cells'][$across ? $variant['options'][$across] ?? 0 : 0] = $variant;
        }
        ksort($rows);
        $used = array_merge([], ...array_map(fn ($row) => array_keys($row['cells']), array_values($rows)));

        return ['columns' => $across ? array_intersect_key($labels[$across], array_flip($used)) : [0 => __('Qty')], 'rows' => array_values($rows)];
    }
}
