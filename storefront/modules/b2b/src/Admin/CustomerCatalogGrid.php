<?php

namespace Laragento\B2B\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\B2B\Baskets;
use Laragento\B2B\CustomerCatalog;

/** All products and categories that are hidden or shown for somebody */
class CustomerCatalogGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Customer catalog');
    }

    public function resource(): string
    {
        return 'Magento_Catalog::products';
    }

    protected function describe(): array
    {
        return [
            'owner' => ['label' => __('Type'), 'element' => 'select', 'options' => [CustomerCatalog::EVERYONE => __('Everyone'), CustomerCatalog::COMPANY => __('Company'), CustomerCatalog::CUSTOMER => __('Customer')]],
            'name' => __('Name'),
            'sku' => 'SKU',
            'target_id' => ['label' => __('Category'), 'element' => 'select', 'options' => app(Baskets::class)->allCategories()],
            'is_shown' => ['label' => __('Shown'), 'element' => 'select', 'options' => [1 => __('Yes'), 0 => __('No')]],
            'website_id' => ['label' => __('Website'), 'element' => 'select', 'options' => app(Websites::class)->list()],
            'author' => __('Admin'),
            'updated_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    protected function query(): Builder
    {
        return app(CustomerCatalog::class)->list();
    }

    public function find(int $id): ?array
    {
        $rule = app(CustomerCatalog::class)->list()->where('id', $id)->first();

        return $rule ? ['title' => $rule->name ?? __('Everyone'), 'rule' => $rule] : null;
    }
}
