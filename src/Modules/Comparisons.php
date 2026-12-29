<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/** Products side by side. The list of a customer is the same one that Magento shows; the list of a guest is kept by the application */
class Comparisons extends Module
{
    /** More products do not fit on a screen, and each one makes the page longer */
    public const LIMIT = 10;

    /**
     * @param int[] $ids of the products
     * @return array{products: array, attributes: array} products as in Products::make()->cards(); attributes are
     *     ['code', 'label', 'is_html', 'values' => [ID of the product => text]], only those that one of the products has
     */
    public function of(array $ids, int $group = 0, int|string|null $store = null): array
    {
        $products = Products::make()->cards(array_slice(array_values(array_unique($ids)), 0, static::LIMIT), $group, $store);

        return ['products' => $products, 'attributes' => Products::make()->comparable(array_column($products, 'id'), $store)];
    }

    /** @return int[] IDs of the products of a customer, the first added is first */
    public function ids(CustomerEntity $customer): array
    {
        return $this->table('catalog_compare_item')->where('customer_id', $customer->entity_id)->orderBy('catalog_compare_item_id')
            ->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return array as of() */
    public function ofCustomer(CustomerEntity $customer, int|string|null $store = null): array
    {
        return $this->of($this->ids($customer), (int) $customer->group_id, $store);
    }

    public function add(CustomerEntity $customer, int|string $product, int|string|null $store = null): void
    {
        $productId = $this->productId($product);
        $this->insert($customer, $this->with($this->ids($customer), $productId, $store), $store);
    }

    /**
     * A list with one more product, for a guest too
     *
     * @param int[] $ids
     * @return int[]
     */
    public function with(array $ids, int|string $product, int|string|null $store = null): array
    {
        $productId = $this->productId($product);
        if (in_array($productId, $ids, true)) {
            return $ids;
        }
        if (! Products::make()->cards([$productId], 0, $store, 'id')) {
            throw new ModuleException('There is no such product in the shop');
        }
        if (count($ids) >= static::LIMIT) {
            throw new ModuleException('The comparison is full, remove a product first');
        }

        return [...$ids, $productId];
    }

    /** The list of a guest who has logged in. What does not fit is left out: it must not stop the login */
    public function giveTo(CustomerEntity $customer, array $ids, int|string|null $store = null): void
    {
        $known = array_keys($this->types($ids));
        $this->insert($customer, array_slice(array_unique([...$this->ids($customer), ...array_intersect($ids, $known)]), 0, static::LIMIT), $store);
    }

    public function remove(CustomerEntity $customer, int|string $product): void
    {
        $this->table('catalog_compare_item')->where('customer_id', $customer->entity_id)->where('product_id', $this->productId($product))->delete();
    }

    public function clear(CustomerEntity $customer): void
    {
        $this->table('catalog_compare_item')->where('customer_id', $customer->entity_id)->delete();
    }

    /** Only those that the customer does not have yet */
    protected function insert(CustomerEntity $customer, array $ids, int|string|null $store): void
    {
        $new = array_diff($ids, $this->ids($customer));
        if (! $new) {
            return;
        }
        // GraphQL of Magento reads the items by the list, its pages by the customer
        $list = $this->table('catalog_compare_list')->where('customer_id', $customer->entity_id)->value('list_id');
        $storeId = $this->storeId($store);
        $this->table('catalog_compare_item')->insert(array_map(fn ($id) => [
            'customer_id' => $customer->entity_id, 'product_id' => $id, 'store_id' => $storeId, 'list_id' => $list,
        ], array_values($new)));
    }
}
