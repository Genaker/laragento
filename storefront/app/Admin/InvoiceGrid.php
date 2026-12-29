<?php

namespace App\Admin;

use Illuminate\Database\Query\Builder;
use Laragento\Modules\Orders;

class InvoiceGrid extends Grid
{
    public function title(): string
    {
        return __('Invoices');
    }

    public function resource(): string
    {
        return 'Magento_Sales::sales_invoice';
    }

    protected function describe(): array
    {
        return [
            'increment_id' => __('Invoice #'),
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
            'order_increment_id' => __('Order #'),
            'billing_name' => __('Name'),
            'state' => ['label' => __('Status'), 'element' => 'select', 'tones' => [1 => 'wait', 2 => 'good', 3 => 'bad'], 'options' => [1 => __('Pending'), 2 => __('Paid'), 3 => __('Canceled')]],
            'grand_total' => ['label' => __('Total'), 'type' => 'price', 'currency' => 'order_currency_code'],
            'store_id' => ['label' => __('Store'), 'element' => 'multiselect', 'options' => $this->stores()],
        ];
    }

    protected function query(): Builder
    {
        return $this->db()->table('sales_invoice_grid')->select(['entity_id', 'order_currency_code', ...array_keys($this->fields())]);
    }

    public function find(int $id): ?array
    {
        $invoice = Orders::make()->invoice($id);

        return $invoice ? ['title' => __('Invoice #:number', ['number' => $invoice['number']]), 'invoice' => $invoice,
            'order' => (int) $this->db()->table('sales_invoice')->where('entity_id', $id)->value('order_id')] : null;
    }
}
