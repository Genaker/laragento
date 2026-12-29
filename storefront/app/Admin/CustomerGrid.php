<?php

namespace App\Admin;

use Illuminate\Database\Query\Builder;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Addresses;
use Laragento\Modules\Customers;
use Laragento\Modules\Orders;

class CustomerGrid extends Grid
{
    public function title(): string
    {
        return __('Customers');
    }

    public function resource(): string
    {
        return 'Magento_Customer::manage';
    }

    protected function describe(): array
    {
        return [
            'entity_id' => ['label' => 'ID', 'type' => 'number'],
            'firstname' => __('First Name'),
            'lastname' => __('Last Name'),
            'email' => __('Email'),
            'group_id' => ['label' => __('Group'), 'element' => 'multiselect', 'options' => $this->groups()],
            'website_id' => ['label' => __('Website'), 'element' => 'multiselect', 'options' => $this->websites()],
            'created_at' => ['label' => __('Registered'), 'type' => 'datetime'],
        ];
    }

    /** Not customer_grid_flat: it knows a new customer only after the indexer */
    protected function query(): Builder
    {
        return $this->db()->table('customer_entity')->select(array_keys($this->fields()));
    }

    public function find(int $id): ?array
    {
        $customer = CustomerEntity::find($id);

        return $customer ? [
            'title' => trim("{$customer->firstname} {$customer->lastname}"),
            'customer' => Customers::make()->get($customer, ['is_subscribed']),
            'group' => $this->groups()[$customer->group_id] ?? '', 'website' => $this->websites()[$customer->website_id] ?? '',
            'addresses' => Addresses::make()->list($customer),
            'orders' => Orders::make()->ofCustomer($customer, 1, 20),
            'ids' => $this->db()->table('sales_order')->where('customer_id', $id)->orderByDesc('entity_id')->limit(200)->pluck('entity_id', 'increment_id')->all(),
        ] : null;
    }

    protected function groups(): array
    {
        return $this->db()->table('customer_group')->where('customer_group_id', '>', 0)->orderBy('customer_group_id')->pluck('customer_group_code', 'customer_group_id')->all();
    }

    protected function websites(): array
    {
        return $this->db()->table('store_website')->where('website_id', '>', 0)->orderBy('website_id')->pluck('name', 'website_id')->all();
    }
}
