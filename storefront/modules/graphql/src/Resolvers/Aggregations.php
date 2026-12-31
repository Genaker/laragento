<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Attributes;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Products;

class Aggregations implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $counts = $value['counts'];
        $isDirect = $args['filter']['category']['includeDirectChildrenOnly'] ?? false;
        $filters = $this->filters($counts['narrowed']);

        return array_values(array_filter([
            $this->prices($counts['steps']), $this->categories($counts['categories'], $isDirect ? $value['in_categories'] : null, $context), ...$filters,
        ]));
    }

    private function one(string $code, string $label, array $options, ?int $position = null): ?array
    {
        return $options ? [
            'attribute_code' => $code, 'label' => $label, 'count' => count($options), 'position' => $position,
            'options' => array_map(fn ($option) => ['__typename' => 'AggregationOption'] + $option, $options),
        ] : null;
    }

    /**
     * The ranges of Magento with "Automatic (equalize price ranges)": ten times smaller steps, until there are two ranges
     *
     * @param  array<int, int>  $steps  whole number of a price => how many products
     */
    private function prices(array $steps): ?array
    {
        if (! $steps) {
            return null;
        }
        for ($range = 10 ** (strlen((string) max(array_keys($steps))) - 1); ; $range = intdiv($range, 10)) {
            $ranges = [];
            foreach ($steps as $price => $products) {
                $from = intdiv($price, $range) * $range;
                $ranges[$from] = ($ranges[$from] ?? 0) + $products;
            }
            if (count($ranges) > 1 || $range <= 10) {
                break;
            }
        }
        ksort($ranges);

        return $this->one('price', 'Price', array_map(fn ($from, $products) => ['label' => $from.'-'.($from + $range), 'value' => $from.'_'.($from + $range), 'count' => $products],
            array_keys($ranges), $ranges));
    }

    /** @param int[]|null $parents only the categories right under these */
    private function categories(array $counts, ?array $parents, Context $context): ?array
    {
        $shown = Finder::make()->categories(['ids' => array_keys($counts)] + ($parents ? ['parents' => $parents] : []), $context->store());
        unset($shown[Finder::make()->root($context->store())]);
        $set = $context->categories(['aggregations'], ['name']);
        $set->add(array_keys($shown));
        ksort($counts);
        arsort($counts);
        $options = [];
        foreach (array_intersect_key($counts, $shown) as $id => $products) {
            $options[] = ['label' => $set->one($id)->value('name'), 'value' => Uid::of($id), 'count' => $products];
        }

        return $this->one('category_uid', 'Category', $options);
    }

    private function filters(array $filters): array
    {
        $attributes = Attributes::make()->all('catalog_product');

        return array_map(fn ($filter) => $this->one($filter['code'], $filter['label'], array_map(
            fn ($option) => ['label' => $option['label'], 'value' => (string) $option['id'], 'count' => $option['count']], $filter['options']
        ), $attributes[$filter['code']]['position']), $filters);
    }
}
