<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;
use Laragento\Models\Quote;

/** The stock of an order: locks and checks what the cart wants, then takes it off the stock. Both inside the transaction of Checkout::place() */
class OrderStock extends Module
{
    /** @var string[] tags of the products that the order has sold out */
    private array $soldOut = [];

    /** The tags of the pages that are old now; asked once after the order. @return string[] */
    public function soldOut(): array
    {
        [$tags, $this->soldOut] = [$this->soldOut, []];

        return $tags;
    }

    /** Takes the products from the stock. @return array of ['product', 'sku', 'qty'] */
    public function reserve(Quote $cart): array
    {
        $this->soldOut = [];
        // MySQL shows a transaction the data as it was at the first usual SELECT, so until the products are locked every SELECT locks too.
        // Otherwise an order that has waited for another one sees the old quantity, and the last product is sold twice
        $items = $this->table('quote_item')->where('quote_id', $cart->entity_id)->lockForUpdate()->get();
        $quantities = $items->whereNull('parent_item_id')->pluck('qty', 'item_id');
        $parents = $items->pluck('parent_item_id')->filter()->flip();
        $sold = [];
        foreach ($items as $item) {
            if (! isset($parents[$item->item_id])) {
                $sold[$item->product_id] = [
                    'product' => (int) $item->product_id, 'sku' => $item->sku,
                    'qty' => ($sold[$item->product_id]['qty'] ?? 0) + (float) ($quantities[$item->parent_item_id ?? $item->item_id]),
                ];
            }
        }
        // always in the same order, so two orders do not wait for each other
        ksort($sold);
        $this->table('cataloginventory_stock_item')->whereIntegerInRaw('product_id', array_keys($sold))->orderBy('product_id')->lockForUpdate()->get(['item_id']);
        $cart->refresh();
        // with options the SKU in the cart is longer
        $skus = $this->table('catalog_product_entity')->whereIntegerInRaw('entity_id', array_keys($sold))->pluck('sku', 'entity_id');
        foreach ($sold as $id => $line) {
            $sold[$id]['sku'] = $skus[$id] ?? $line['sku'];
        }
        $enabled = CatalogProductEntity::forStore((int) $cart->store_id)->select('entity_id')
            ->whereIntegerInRaw('entity_id', Catalog::make()->shown($items->pluck('product_id')->map(fn ($id) => (int) $id)->all(), (int) $cart->store_id))->whereAttribute('status', 1)->pluck('entity_id')->all();
        foreach ($items as $item) {
            if (! in_array((int) $item->product_id, array_map('intval', $enabled), true)) {
                throw new ModuleException("The product {$item->sku} is not for sale any more");
            }
        }
        foreach ($sold as $line) {
            if (Stock::make()->check($line['product'], $line['qty'], (int) $cart->customer_group_id, (int) $cart->store_id)) {
                throw new ModuleException("There are not enough {$line['sku']}");
            }
        }

        return array_values($sold);
    }

    /** The stock: with Multi-Source Inventory a sold product is reserved until it is shipped */
    public function subtract(array $sold, int $storeId, string $number, int $orderId): void
    {
        if (Inventory::make()->isOn()) {
            $changes = array_map(fn ($line) => -$line['qty'], array_column($sold, null, 'product'));
            Inventory::make()->reserve($changes, $storeId, 'order_placed', $orderId, $number);
            array_push($this->soldOut, ...array_map(fn ($id) => "cat_p_{$id}", Stock::make()->follow(array_keys($changes), $storeId)));

            return;
        }
        if (! Settings::make()->isOn('cataloginventory/options/can_subtract')) {
            return;
        }
        foreach ($sold as $line) {
            // null is a product that nobody counts
            if (Stock::make()->subtract($line['product'], $line['qty'])) {
                $this->soldOut[] = "cat_p_{$line['product']}";
            }
        }
    }
}
