<?php

namespace Laragento\GraphQl\Resolvers\Cart;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\CartRows;
use Laragento\GraphQl\Page;
use Laragento\GraphQl\Resolver;

class ItemsPage implements Resolver
{
    public function __construct(private readonly Items $items) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $page = Page::of($args);
        $sort = $args['sort'] ?? ['field' => 'ITEM_ID', 'order' => 'ASC'];
        $lines = CartRows::make()->cartLines((int) $value['quote']->entity_id);
        $field = strtolower($sort['field']);
        usort($lines, fn ($a, $b) => ($sort['order'] === 'DESC' ? -1 : 1) * ([$a->{$field} ?? null, $a->item_id] <=> [$b->{$field} ?? null, $b->item_id]));
        $asked = $info->getFieldSelection(2)['items'] ?? [];

        return [
            'items' => $this->items->of($page->slice($lines), $value['quote'], $context, [...$info->path, 'items'], is_array($asked) ? $asked : []),
            'total_count' => count($lines),
            'page_info' => $page->info($page->pages(count($lines))),
        ];
    }
}
