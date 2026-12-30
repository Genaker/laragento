<?php

namespace Laragento\B2B\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\B2B\CustomerPrices;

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
            'scope' => ['label' => __('For'), 'element' => 'select', 'options' => [CustomerPrices::PRODUCT => __('Product'), CustomerPrices::BASKET => __('Basket'), CustomerPrices::ALL => __('All products')]],
            'sku' => 'SKU',
            'basket' => __('Basket'),
            'qty' => ['label' => __('From quantity'), 'type' => 'number'],
            'price' => ['label' => __('Price'), 'type' => 'price'],
            'percent' => ['label' => __('Discount, %'), 'type' => 'number'],
            'from_date' => ['label' => __('From day'), 'hidden' => true],
            'to_date' => ['label' => __('To day'), 'hidden' => true],
            'website_id' => ['label' => __('Website'), 'element' => 'select', 'options' => app(Websites::class)->list()],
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

        return $price ? ['title' => $price->name, 'price' => $price] : null;
    }
}
