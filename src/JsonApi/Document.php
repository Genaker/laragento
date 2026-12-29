<?php

namespace Laragento\JsonApi;

use Laragento\Modules\Products;

/** Turns an answer of the API into what a JSON:API document consists of; the names are the schemas of ApiDocs */
class Document
{
    /** Parts of a product that are other products */
    private const LINKS = ['related', 'upsell', 'crosssell'];

    /**
     * @param string $schema 'Product', 'Card[]' and so on
     * @param array<string, string> $names what is in the braces of the address
     * @return array{data?: array|null, meta?: array, pages?: array} data as in Resource; pages is [page, pages]
     */
    public static function of(string $schema, array $answer, array $names = [], string $path = ''): array
    {
        return match ($schema) {
            'Card', 'Product' => ['data' => static::product($answer)],
            'Card[]' => ['data' => array_map(static::product(...), $answer)],
            'ProductList' => static::products($answer),
            'Comparison' => ['data' => array_map(static::product(...), $answer['products'] ?? []), 'meta' => ['attributes' => $answer['attributes'] ?? []]],
            'SharedWishlist' => ['data' => array_map(static::product(...), $answer['items'] ?? []), 'meta' => array_diff_key($answer, ['items' => 1])],
            'Category' => static::category($answer),
            'MenuItem[]' => ['data' => array_map(static::menu(...), $answer)],
            'Page' => static::page($answer),
            'StoreView[]' => ['data' => static::list('stores', $answer)],
            'Rating[]' => ['data' => static::list('ratings', $answer)],
            'Payment[]' => ['data' => static::list('payments', $answer, 'code')],
            'Agreement[]' => ['data' => static::list('agreements', $answer)],
            'Address[]' => ['data' => static::list('addresses', $answer)],
            'Customer' => ['data' => static::one('customers', $answer)],
            'Login' => ['data' => static::one('customers', $answer['customer']), 'meta' => ['token' => $answer['token']]],
            'Cart' => ['data' => static::one('carts', $answer)],
            'Reorder' => ['data' => static::one('carts', $answer['cart']), 'meta' => ['missed' => $answer['missed']]],
            'Totals' => ['data' => ['type' => 'totals', 'id' => $names['cart'], 'attributes' => $answer]],
            'Created' => ['data' => static::one('reviews', $answer)],
            'Reviews' => ['data' => static::list('reviews', $answer['items']), 'meta' => ['total' => $answer['total'], 'summary' => $answer['summary']],
                'pages' => [$answer['page'], $answer['pages']]],
            'OrderNumber' => ['data' => ['type' => 'orders', 'id' => $answer['number'], 'attributes' => $answer]],
            'OrderList' => ['data' => static::list('orders', $answer['items'], 'number'), 'meta' => ['total' => $answer['total']],
                'pages' => [$answer['page'], $answer['pages']]],
            default => match ($path) {
                'customer/orders/{number}' => ['data' => ['type' => 'orders', 'id' => $names['number'], 'attributes' => $answer]],
                'orders/find' => ['data' => static::one('orders', $answer, 'number')],
                'customer/alerts' => ['data' => array_map(static::alert(...), $answer)],
                'customer/wishlist' => ['data' => array_map(static::wish(...), $answer)],
                'currencies' => ['data' => array_map(fn ($code) => ['type' => 'currencies', 'id' => $code, 'attributes' => ['rate' => $answer[$code]]], array_keys($answer))],
                'countries' => ['data' => array_map(fn ($code) => ['type' => 'countries', 'id' => $code, 'attributes' => $answer[$code]], array_keys($answer))],
                // a part of a product, or the filters: it is not an object with an ID
                default => ['meta' => str_starts_with($path, 'products/') ? [basename($path) => $answer] : $answer],
            },
        };
    }

    private static function one(string $type, array $data, string $key = 'id'): array
    {
        $id = $data[$key];
        unset($data['id']);

        return ['type' => $type, 'id' => $id, 'attributes' => $data];
    }

    private static function list(string $type, array $rows, string $key = 'id'): array
    {
        return array_map(fn ($row) => static::one($type, $row, $key), array_values($rows));
    }

    private static function product(array $data): array
    {
        $links = array_intersect_key($data, array_flip(self::LINKS));
        $product = static::one('products', array_diff_key($data, $links));
        // "type" is the word of the standard, an attribute cannot have this name
        if (array_key_exists('type', $product['attributes'])) {
            $product['attributes'] = ['product_type' => $product['attributes']['type']] + $product['attributes'];
            unset($product['attributes']['type']);
        }

        return $product + ['relationships' => array_map(fn ($cards) => array_map(static::product(...), $cards), $links)];
    }

    private static function products(array $list): array
    {
        return [
            'data' => array_map(static::product(...), $list['items']),
            'meta' => ['total' => $list['total'], 'filters' => $list['filters'], 'price' => $list['price']],
            'pages' => [$list['page'], $list['pages']],
        ];
    }

    private static function category(array $data): array
    {
        $products = isset($data['products']) ? static::products($data['products']) : null;
        $around = array_map(fn ($categories) => static::list('categories', $categories), ['parents' => $data['parents'], 'children' => $data['children']]);

        return [
            'data' => static::one('categories', array_diff_key($data, ['parents' => 1, 'children' => 1, 'products' => 1]))
                + ['relationships' => $around + ($products ? ['products' => $products['data']] : [])],
        ] + array_diff_key($products ?? [], ['data' => 1]);
    }

    private static function menu(array $item): array
    {
        return static::one('categories', array_diff_key($item, ['children' => 1]))
            + ['relationships' => ['children' => array_map(static::menu(...), $item['children'])]];
    }

    private static function page(array $page): array
    {
        $about = ['meta' => ['page' => array_diff_key($page, ['content' => 1])]];
        $found = match (true) {
            empty($page['content']) => [],
            $page['type'] === 'product' => ['data' => static::product($page['content'])],
            default => static::category($page['content']),
        };

        return array_merge_recursive($found, $about);
    }

    private static function alert(array $item): array
    {
        $own = ['alert' => $item['alert'], 'since' => $item['since']];

        return ['type' => 'alerts', 'id' => "{$item['alert']}-{$item['id']}", 'attributes' => $own,
            'relationships' => ['product' => static::product(array_diff_key($item, $own))]];
    }

    private static function wish(array $item): array
    {
        $own = ['qty' => $item['qty'], 'added_at' => $item['added_at']];

        return ['type' => 'wishlist-items', 'id' => $item['item'], 'attributes' => $own,
            'relationships' => ['product' => static::product(array_diff_key($item, $own + ['item' => 1]))]];
    }
}
