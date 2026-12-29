<?php

namespace App\Admin;

use Illuminate\Database\Query\Builder;
use Laragento\Modules\Orders;

class OrderGrid extends Grid
{
    public function title(): string
    {
        return __('Orders');
    }

    public function resource(): string
    {
        return 'Magento_Sales::sales_order';
    }

    public function resourceOfRow(): string
    {
        return 'Magento_Sales::actions_view';
    }

    protected function describe(): array
    {
        return [
            'increment_id' => __('Order #'),
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
            'status' => ['label' => __('Status'), 'element' => 'multiselect', 'options' => $this->db()->table('sales_order_status')->orderBy('label')->pluck('label', 'status')->all()],
            'billing_name' => __('Name'),
            'customer_email' => __('Email'),
            'grand_total' => ['label' => __('Total'), 'type' => 'price', 'currency' => 'order_currency_code'],
            'store_id' => ['label' => __('Store'), 'element' => 'multiselect', 'options' => $this->stores()],
        ];
    }

    protected function query(): Builder
    {
        return $this->db()->table('sales_order_grid')->select(['entity_id', 'order_currency_code', ...array_keys($this->fields())]);
    }

    public function find(int $id): ?array
    {
        $order = Orders::make()->full($id);

        return $order ? ['title' => __('Order # :number', ['number' => $order['number']]), 'order' => $order] : null;
    }
}
