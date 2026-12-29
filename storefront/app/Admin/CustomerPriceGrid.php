<?php

namespace App\Admin;

use App\Enterprise\CustomerPrices;
use Illuminate\Database\Query\Builder;

/** All prices for customers and companies together. They are changed on the pages of the customer, the company and the product */
class CustomerPriceGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Customer prices');
    }

    public function resource(): string
    {
        return 'Magento_Catalog::products';
    }

    protected function describe(): array
    {
        return [
            'owner' => ['label' => __('Type'), 'element' => 'select', 'options' => [CustomerPrices::CUSTOMER => __('Customer'), CustomerPrices::COMPANY => __('Company')]],
            'name' => __('Name'),
            'sku' => 'SKU',
            'qty' => ['label' => __('From quantity'), 'type' => 'number'],
            'price' => ['label' => __('Price'), 'type' => 'price'],
            'author' => __('Admin'),
            'updated_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    protected function query(): Builder
    {
        return app(CustomerPrices::class)->list();
    }

    public function find(int $id): ?array
    {
        $price = app(CustomerPrices::class)->list()->where('id', $id)->first();

        return $price ? ['title' => "{$price->name}, {$price->sku}", 'price' => $price] : null;
    }
}
