<?php

namespace App\Admin;

use Illuminate\Database\Query\Builder;
use Laragento\Modules\Orders;
use Laragento\Modules\Settings;

class OrderGrid extends Grid
{
    /** The state of Magento => the color, so a status of your own has the color of its state */
    protected const TONES = [
        'new' => 'wait', 'pending_payment' => 'wait', 'processing' => 'work', 'complete' => 'good', 'closed' => 'gray', 'canceled' => 'bad',
        'holded' => 'stop', 'payment_review' => 'stop',
    ];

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
            'status' => ['label' => __('Status'), 'element' => 'multiselect', 'tones' => $this->tones(), 'options' => $this->db()->table('sales_order_status')->orderBy('label')->pluck('label', 'status')->all()],
            'billing_name' => __('Name'),
            'customer_email' => __('Email'),
            'grand_total' => ['label' => __('Total'), 'type' => 'price', 'currency' => 'order_currency_code'],
            'store_id' => ['label' => __('Store'), 'element' => 'multiselect', 'options' => $this->stores()],
        ];
    }

    /** @return array<string, string> status => color */
    protected function tones(): array
    {
        $states = $this->db()->table('sales_order_status_state')->orderBy('is_default')->orderByDesc('state')->pluck('state', 'status')->all();

        return array_filter(array_map(fn ($state) => self::TONES[$state] ?? null, $states)) + ['pending_paypal' => 'wait', 'paypal_reversed' => 'stop', 'paypal_canceled_reversal' => 'stop'];
    }

    protected function query(): Builder
    {
        return $this->db()->table('sales_order_grid')->select(['entity_id', 'order_currency_code', ...array_keys($this->fields())]);
    }

    public function find(int $id): ?array
    {
        $order = Orders::make()->full($id);

        return $order ? [
            'title' => __('Order # :number', ['number' => $order['number']]), 'order' => $order, 'tone' => self::TONES[$order['state']] ?? 'gray',
            'about' => $this->about($id), 'choices' => $this->statusesOf($order['state']), 'statuses' => $this->statusesOfItems($id), 'transactions' => $this->transactions($id),
            'invoices' => $this->db()->table('sales_invoice')->where('order_id', $id)->pluck('entity_id', 'increment_id')->all(),
        ] : null;
    }

    /** @return array<string, string> status => label, which an order in this state can have */
    public function statusesOf(string $state): array
    {
        return $this->db()->table('sales_order_status_state as s')->join('sales_order_status as l', 'l.status', '=', 's.status')->where('s.state', $state)
            ->orderByDesc('s.is_default')->pluck('l.label', 's.status')->all();
    }

    /** What a customer does not see in the account */
    protected function about(int $id): array
    {
        $row = $this->db()->table('sales_order as o')->leftJoin('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')
            ->leftJoin('customer_group as g', 'g.customer_group_id', '=', 'o.customer_group_id')->where('o.entity_id', $id)->first([
                'o.status', 'o.created_at', 'o.email_sent', 'o.store_id', 'o.store_name', 'o.remote_ip', 'o.base_currency_code', 'o.order_currency_code', 'o.base_grand_total',
                'o.base_to_order_rate', 'o.total_due', 'o.customer_note', 'o.customer_taxvat', 'o.coupon_rule_name', 'o.relation_parent_id', 'o.relation_parent_real_id',
                'o.relation_child_id', 'o.relation_child_real_id', 'g.customer_group_code as group', 'p.last_trans_id', 'p.cc_last_4', 'p.po_number',
            ]);
        if (Settings::make()->isOn('sales/general/hide_customer_ip', (int) $row->store_id)) {
            $row->remote_ip = null;
        }

        return (array) $row;
    }

    /** @return array<int, string[]> ID of the item => its status and the color, by the rules of Magento\Sales\Model\Order\Item::getStatusId() */
    protected function statusesOfItems(int $id): array
    {
        $rows = $this->db()->table('sales_order_item')->where('order_id', $id)->get();
        $inside = $rows->groupBy('parent_item_id');

        return $rows->mapWithKeys(function ($row) use ($inside) {
            [$ordered, $canceled, $invoiced, $refunded, $shipped] = array_map(floatval(...),
                [$row->qty_ordered, $row->qty_canceled, $row->qty_invoiced, $row->qty_refunded, $row->qty_shipped]);
            $backordered = (float) $row->qty_backordered ?: (float) ($inside[$row->item_id] ?? collect())->sum('qty_backordered');
            $left = $ordered - $canceled - $refunded;

            return [(int) $row->item_id => match (true) {
                ! $invoiced && ! $shipped && ! $refunded && ! $canceled && ! $backordered => [__('Ordered'), 'wait'],
                $shipped && $invoiced && $left === $shipped => [__('Shipped'), 'good'],
                $invoiced && ! $shipped && $left === $invoiced => [__('Invoiced'), 'work'],
                $backordered && $left === $backordered => [__('Backordered'), 'stop'],
                $refunded && $ordered === $refunded => [__('Refunded'), 'gray'],
                $canceled && $ordered === $canceled => [__('Canceled'), 'bad'],
                max($shipped, $invoiced) < $left => [__('Partial'), 'work'],
                default => [__('Mixed'), 'work'],
            }];
        })->all();
    }

    protected function transactions(int $id): array
    {
        return $this->db()->table('sales_payment_transaction')->where('order_id', $id)->orderBy('transaction_id')
            ->get(['txn_id', 'parent_txn_id', 'txn_type', 'is_closed', 'created_at'])->all();
    }
}
