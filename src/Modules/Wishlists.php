<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/** The wish list of a customer, the same one that Magento shows */
class Wishlists extends Module
{
    /** @return array of ['item' => ID, 'qty', 'added_at'] with everything of Products::cards(); the last added is first */
    public static function items(CustomerEntity $customer, int|string|null $store = null): array
    {
        $rows = static::table('wishlist_item as i')->join('wishlist as w', 'w.wishlist_id', '=', 'i.wishlist_id')
            ->where('w.customer_id', $customer->entity_id)->orderByDesc('i.added_at')->orderByDesc('i.wishlist_item_id')
            ->get(['i.wishlist_item_id', 'i.product_id', 'i.qty', 'i.added_at']);
        $cards = array_column(Products::cards($rows->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all(), (int) $customer->group_id, $store), null, 'id');

        return $rows->filter(fn ($row) => isset($cards[$row->product_id]))->map(fn ($row) => [
            'item' => (int) $row->wishlist_item_id, 'qty' => (float) $row->qty, 'added_at' => $row->added_at,
        ] + $cards[$row->product_id])->values()->all();
    }

    /** @return array<int, int> ID of the product => ID of the item, to show what is in the list already */
    public static function ids(CustomerEntity $customer): array
    {
        return static::table('wishlist_item as i')->join('wishlist as w', 'w.wishlist_id', '=', 'i.wishlist_id')
            ->where('w.customer_id', $customer->entity_id)->orderBy('i.wishlist_item_id')
            ->pluck('i.wishlist_item_id', 'i.product_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return int ID of the item; a product that is there already gets a larger quantity, as in Magento */
    public static function add(CustomerEntity $customer, int|string $product, float $qty = 1, int|string|null $store = null): int
    {
        $productId = static::productId($product);
        if ($qty <= 0) {
            throw new ModuleException('The quantity must be more than zero');
        }
        if (! Products::cards([$productId], (int) $customer->group_id, $store)) {
            throw new ModuleException('There is no such product in the shop');
        }
        $storeId = static::storeId($store);

        return static::db()->transaction(function () use ($customer, $productId, $qty, $storeId) {
            // a customer has one list, also when two requests come at the same time
            static::table('wishlist')->insertOrIgnore([
                'customer_id' => $customer->entity_id, 'shared' => 0, 'sharing_code' => bin2hex(random_bytes(16)), 'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $list = static::table('wishlist')->where('customer_id', $customer->entity_id)->lockForUpdate()->value('wishlist_id');
            // the same product with chosen options, added in Magento, is another item
            $same = static::table('wishlist_item as i')->where('i.wishlist_id', $list)->where('i.product_id', $productId)
                ->whereNotExists(fn ($other) => $other->from('wishlist_item_option as o')->whereColumn('o.wishlist_item_id', 'i.wishlist_item_id')
                    ->where('o.code', '<>', 'info_buyRequest'))->first(['i.wishlist_item_id', 'i.qty']);
            if ($same) {
                static::table('wishlist_item')->where('wishlist_item_id', $same->wishlist_item_id)->update(['qty' => $same->qty + $qty]);

                return (int) $same->wishlist_item_id;
            }
            $id = static::table('wishlist_item')->insertGetId([
                'wishlist_id' => $list, 'product_id' => $productId, 'store_id' => $storeId, 'added_at' => gmdate('Y-m-d H:i:s'), 'qty' => $qty,
            ], 'wishlist_item_id');
            static::table('wishlist_item_option')->insert([
                'wishlist_item_id' => $id, 'product_id' => $productId, 'code' => 'info_buyRequest',
                'value' => json_encode(['product' => $productId, 'qty' => $qty]),
            ]);

            return (int) $id;
        });
    }

    /** An item of another customer stays */
    public static function remove(CustomerEntity $customer, int $item): void
    {
        static::table('wishlist_item')->where('wishlist_item_id', $item)
            ->whereIn('wishlist_id', fn ($mine) => $mine->from('wishlist')->where('customer_id', $customer->entity_id)->select('wishlist_id'))
            ->delete();
    }
}
