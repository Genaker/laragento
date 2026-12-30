<?php

namespace Laragento\B2B\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\B2B\Baskets;

/** Groups of products and categories with their own prices */
class BasketGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Baskets');
    }

    public function resource(): string
    {
        return 'Magento_Catalog::products';
    }

    protected function describe(): array
    {
        return [
            'id' => ['label' => 'ID', 'type' => 'number'],
            'name' => __('Name'),
            'products' => ['label' => __('Products'), 'type' => 'number'],
            'categories' => ['label' => __('Categories'), 'type' => 'number'],
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    protected function query(): Builder
    {
        $baskets = $this->db()->table('laragento_basket as c')->select(['c.id', 'c.name', 'c.created_at'])
            ->selectSub($this->db()->table('laragento_basket_product as m')->whereColumn('m.basket_id', 'c.id')->selectRaw('count(*)'), 'products')
            ->selectSub($this->db()->table('laragento_basket_category as m')->whereColumn('m.basket_id', 'c.id')->selectRaw('count(*)'), 'categories');

        return $this->db()->query()->fromSub($baskets, 'baskets');
    }

    public function find(int $id): ?array
    {
        $basket = app(Baskets::class)->find($id);

        return $basket ? ['title' => $basket->name, 'basket' => $basket, 'products' => app(Baskets::class)->products($id), 'categories' => app(Baskets::class)->categories($id), 'allCategories' => app(Baskets::class)->allCategories()] : null;
    }
}
