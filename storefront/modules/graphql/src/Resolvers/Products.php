<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Category;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Page;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Categories;
use Laragento\Modules\Search;
use Laragento\Modules\Settings;

class Products implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return $this->find($args, $context, $info);
    }

    public function find(array $args, Context $context, ResolveInfo $info): array
    {
        $search = trim((string) ($args['search'] ?? ''));
        if ($search === '' && empty($args['filter'])) {
            throw new GraphQlException("'search' or 'filter' input argument is required.");
        }
        $page = Page::of($args, self::MOST);
        $asked = $info->getFieldSelection(1);
        [$filters, $categories, $ids] = $this->split($args['filter'] ?? [], $context->store());
        $found = $this->read($search, $filters, $categories, $ids, $this->sort($args['sort'] ?? []), $page, $context, [
            'items.id', 'total', 'page', 'pages', ...(isset($asked['aggregations']) ? ['narrowed', 'steps', 'categories'] : []),
        ]);

        return $this->answer($found, $page, $context, $info) + [
            // for Aggregations
            'counts' => $found, 'in_categories' => $categories, 'suggestions' => [],
        ];
    }

    /** The products of a category that is in a list of categories: all of them are read together */
    public function ofCategory(Category $category, array $args, Context $context, ResolveInfo $info): array
    {
        $page = Page::of($args, self::MOST);
        $name = 'products '.json_encode([$args['sort'] ?? null, $page->number, $page->size]);
        $found = $category->part($name, fn (array $ids) => Categories::make()->productsOfMany(
            $ids, [], $this->sort($args['sort'] ?? []), $page->number, $page->size, $context->group(), $context->store(), ['items.id', 'total', 'page', 'pages']
        ));
        foreach ($category->set->loaded($name) as $others) {
            $context->products([...$info->path, 'items'], [])->add(array_column($others['items'], 'id'));
        }

        return $this->answer($found, $page, $context, $info);
    }

    private function answer(array $found, Page $page, Context $context, ResolveInfo $info): array
    {
        $asked = $info->getFieldSelection(1);
        $pages = $found['total'] ? $found['pages'] : 0;
        if ($page->number > $pages && $found['total']) {
            throw $page->tooFar($pages);
        }
        $fields = is_array($asked['items'] ?? null) ? array_keys($asked['items']) : [];

        return [
            'items' => $found['total'] ? $context->products([...$info->path, 'items'], $fields)->add(array_column($found['items'], 'id')) : [],
            'total_count' => $found['total'], 'page_info' => $page->info($pages),
        ];
    }

    private const MOST = 200;

    /** @param int[] $categories @param int[]|null $ids */
    private function read(string $search, array $filters, array $categories, ?array $ids, string $sort, Page $page, Context $context, array $fields): array
    {
        $about = [$filters, $sort, $page->number, $page->size, $context->group(), $context->store(), $fields];
        if ($search !== '' && ! $categories && $ids === null) {
            return Search::make()->products($search, ...$about);
        }
        if ($search === '' && count($categories) === 1 && $ids === null) {
            return Categories::make()->products($categories[0], ...$about);
        }
        $lists = [];
        if ($search !== '') {
            $lists[] = Search::make()->ids($search, $context->store());
        }
        if ($categories || $search === '' && $ids === null) {
            // the root category has everything that is in the catalog
            $lists[] = Finder::make()->inCategories($categories ?: [Finder::make()->root($context->store())], $context->store());
        }
        if ($ids !== null) {
            $lists[] = $ids;
        }

        $found = array_values(array_intersect(...$lists, ...(count($lists) === 1 ? $lists : [])));
        // without a search they have no order of their own, and the newest is first
        $search === '' && rsort($found);

        return Categories::make()->list($found, ...[...$about, $search === '' ? [2, 4] : [3, 4]]);
    }

    /** @return array{0: array, 1: int[], 2: int[]|null} the filters that the lists know, the categories, and the IDs that all other filters leave */
    private function split(array $filter, int $store): array
    {
        $known = Categories::make()->filterable();
        $filters = $categories = [];
        $ids = null;
        foreach ($filter as $code => $condition) {
            $values = array_values(array_filter([...(array) ($condition['in'] ?? []), $condition['eq'] ?? null], fn ($one) => $one !== null));
            if (in_array($code, ['category_id', 'category_uid', 'category_url_path'], true)) {
                $found = match ($code) {
                    'category_id' => array_map('intval', $values),
                    'category_uid' => array_map(fn ($uid) => (int) Uid::read($uid), $values),
                    default => Finder::make()->having('category', 'url_path', $values, $store),
                };
                // two filters by category are both true
                $categories = $categories ? array_values(array_intersect($categories, $found)) : $found;
                $ids = $categories ? $ids : [];
            } elseif ($code === 'price') {
                $filters['price'] = [$condition['from'] ?? null, $condition['to'] ?? null];
            } elseif (isset($known[$code]) && $values) {
                $filters[$code] = array_map('intval', $values);
            } else {
                if (! isset($condition['match']) && ! array_key_exists('in', $condition) && ! array_key_exists('eq', $condition)) {
                    // nothing is asked of it
                    continue;
                }
                $found = isset($condition['match']) ? Finder::make()->having('product', $code, [$this->words($condition['match'], $store)], $store, isMatch: true)
                    : Finder::make()->having('product', $code, $values, $store);
                $ids = $ids === null ? $found : array_values(array_intersect($ids, $found));
            }
        }

        return [$filters, $categories, $ids];
    }

    /** As Magento: without "%", and not shorter than the shortest search */
    private function words(string $text, int $store): string
    {
        $text = str_replace('%', '', trim($text));
        if (strlen($text) < (int) Settings::make()->get('catalog/search/min_query_length', 3, $store)) {
            throw new GraphQlException('Invalid match filter');
        }

        return $text;
    }

    private function sort(array $sort): string
    {
        $code = array_key_first($sort);
        $isDown = $code !== null && $sort[$code] === 'DESC';

        return match (true) {
            $code === null => 'position,-id',
            // the best is first in the list already
            $code === 'relevance' => $isDown ? 'position,-id' : '-position,id',
            default => ($isDown ? '-' : '').$code.($isDown || $code === 'position' ? ',-id' : ',id'),
        };
    }
}
