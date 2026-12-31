<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Catalog;
use Laragento\Modules\Settings;

class Categories implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        foreach (['currentPage', 'pageSize'] as $name) {
            if ($args[$name] < 1) {
                throw new GraphQlException("{$name} value must be greater than 0.");
            }
        }
        $ids = $this->find($args['filters'] ?? null, $context);
        $pages = (int) ceil(count($ids) / $args['pageSize']);
        if ($args['currentPage'] > max(1, $pages)) {
            throw new GraphQlException("currentPage value {$args['currentPage']} specified is greater than the {$pages} page(s) available.");
        }
        $asked = $info->getFieldSelection(1)['items'] ?? [];

        return [
            'items' => $context->categories([...$info->path, 'items'], is_array($asked) ? array_keys($asked) : [])
                ->add(array_slice($ids, ($args['currentPage'] - 1) * $args['pageSize'], $args['pageSize'])),
            'total_count' => count($ids), 'page_info' => ['current_page' => $args['currentPage'], 'page_size' => $args['pageSize'], 'total_pages' => $pages],
        ];
    }

    /** @return int[] the categories that all these filters leave; without filters it is the root one */
    public function find(?array $filters, Context $context): array
    {
        $finder = Finder::make();
        $store = $context->store();
        $where = [];
        foreach ($filters ?: ['ids' => ['eq' => $finder->root($store)]] as $name => $condition) {
            $values = array_values(array_filter([...(array) ($condition['in'] ?? []), $condition['eq'] ?? null], fn ($one) => $one !== null));
            $values = str_ends_with($name, 'uid') ? array_map(Uid::read(...), $values) : $values;
            $place = str_starts_with($name, 'parent') ? 'parents' : 'ids';
            $found = match ($name) {
                'ids', 'category_uid', 'parent_id', 'parent_category_uid' => array_map('intval', $values),
                'name' => $finder->having('category', 'name', [$this->text((string) ($condition['match'] ?? ''), $store)], $store, isMatch: true),
                default => $finder->having('category', $name, $values, $store),
            };
            $where[$place] = isset($where[$place]) ? array_values(array_intersect($where[$place], $found)) : $found;
        }

        return Catalog::make()->shownCategories(array_keys($finder->categories($where, $store)), $store);
    }

    private function text(string $text, int $store): string
    {
        if (mb_strlen(trim($text)) < (int) Settings::make()->get('catalog/search/min_query_length', 3, $store)) {
            throw new GraphQlException('Invalid match filter. Minimum length is '.Settings::make()->get('catalog/search/min_query_length', 3, $store).'.');
        }

        return $text;
    }
}
