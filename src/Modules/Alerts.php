<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/**
 * "Tell me when it is back in stock" and "when the price is lower". They are on in Stores > Configuration > Catalog > Catalog > Product
 * Alerts. Magento looks at the products and sends the e-mails itself, with its cron.
 */
class Alerts extends Module
{
    public const STOCK = 'stock';

    public const PRICE = 'price';

    public function isOn(string $type, int|string|null $store = null): bool
    {
        return Settings::make()->isOn('catalog/productalert/allow_'.$this->type($type), $this->storeId($store));
    }

    public function add(CustomerEntity $customer, int|string $product, string $type, int|string|null $store = null): void
    {
        $storeId = $this->storeId($store);
        if (! $this->isOn($type, $storeId)) {
            throw new ModuleException('This shop does not send such messages');
        }
        $id = $this->productId($product);
        $card = Products::make()->cards([$id], (int) $customer->group_id, $storeId)[0] ?? throw new ModuleException('There is no such product in the shop');
        if ($type === self::STOCK && $card['in_stock']) {
            throw new ModuleException('This product is in stock');
        }
        $websiteId = $this->websiteId($storeId);
        // Magento tells when the price is lower than now
        $now = ['status' => 0, 'store_id' => $storeId] + ($type === self::PRICE ? ['price' => $card['price']] : []);
        $this->db()->transaction(function () use ($customer, $type, $id, $websiteId, $now) {
            // two clicks make one row
            $this->table('customer_entity')->where('entity_id', $customer->entity_id)->lockForUpdate()->value('entity_id');
            $mine = $this->mine($customer, $type)->where('product_id', $id)->where('website_id', $websiteId);
            if ($mine->exists()) {
                $mine->update($now);

                return;
            }
            $this->table("product_alert_{$type}")->insert($now + [
                'customer_id' => $customer->entity_id, 'product_id' => $id, 'website_id' => $websiteId, 'add_date' => gmdate('Y-m-d H:i:s'), 'send_count' => 0,
            ]);
        });
    }

    /** @return array of ['alert' => stock or price, 'since'] with everything of Products::make()->cards(); only the ones that wait */
    public function list(CustomerEntity $customer, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        $rows = [];
        foreach ([self::STOCK, self::PRICE] as $type) {
            foreach ($this->mine($customer, $type)->where('website_id', $this->websiteId($storeId))->where('status', 0)->orderByDesc('add_date')->get(['product_id', 'add_date']) as $row) {
                $rows[] = ['id' => (int) $row->product_id, 'alert' => $type, 'since' => substr((string) $row->add_date, 0, 10)];
            }
        }
        $cards = array_column(Products::make()->cards(array_values(array_unique(array_column($rows, 'id'))), (int) $customer->group_id, $storeId), null, 'id');

        return array_values(array_map(fn ($row) => $row + $cards[$row['id']], array_filter($rows, fn ($row) => isset($cards[$row['id']]))));
    }

    /** @param int|null $product without it all of this type */
    public function remove(CustomerEntity $customer, string $type, ?int $product = null): void
    {
        $this->mine($customer, $this->type($type))->when($product !== null, fn ($query) => $query->where('product_id', $product))->delete();
    }

    protected function mine(CustomerEntity $customer, string $type): \Illuminate\Database\Query\Builder
    {
        return $this->table("product_alert_{$type}")->where('customer_id', $customer->entity_id);
    }

    protected function type(string $type): string
    {
        return in_array($type, [self::STOCK, self::PRICE], true) ? $type : throw new ModuleException('An alert is about "stock" or "price"');
    }
}
