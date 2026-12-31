<?php

namespace Laragento\GraphQl\Resolvers\Cart;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;

class ItemsPage implements Resolver
{
    public function __construct(private readonly Items $items) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $sort = $args['sort'] ?? ['field' => 'ITEM_ID', 'order' => 'ASC'];
        $lines = Finder::make()->cartLines((int) $value['quote']->entity_id);
        $field = strtolower($sort['field']);
        usort($lines, fn ($a, $b) => ($sort['order'] === 'DESC' ? -1 : 1) * ([$a->{$field} ?? null, $a->item_id] <=> [$b->{$field} ?? null, $b->item_id]));
        $asked = $info->getFieldSelection(2)['items'] ?? [];

        return [
            'items' => $this->items->of(array_slice($lines, ($args['currentPage'] - 1) * $args['pageSize'], $args['pageSize']), $value['quote'], $context, [...$info->path, 'items'], is_array($asked) ? $asked : []),
            'total_count' => count($lines),
            'page_info' => ['current_page' => $args['currentPage'], 'page_size' => $args['pageSize'], 'total_pages' => (int) ceil(count($lines) / $args['pageSize'])],
        ];
    }
}
