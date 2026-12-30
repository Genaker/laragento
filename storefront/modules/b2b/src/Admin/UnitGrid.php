<?php

namespace Laragento\B2B\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;

/** Boxes and pallets of all products; they are changed on the page of a product */
class UnitGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Units of sale');
    }

    public function resource(): string
    {
        return 'Magento_Catalog::products';
    }

    protected function describe(): array
    {
        return [
            'id' => ['label' => 'ID', 'type' => 'number'],
            'sku' => __('SKU'),
            'name' => __('Unit'),
            'qty' => ['label' => __('Pieces in it'), 'type' => 'number'],
            'price' => ['label' => __('Price of a piece'), 'type' => 'price'],
        ];
    }

    protected function query(): Builder
    {
        return $this->db()->query()->fromSub($this->db()->table('laragento_unit as u')->join('catalog_product_entity as e', 'e.entity_id', '=', 'u.product_id')
            ->select(['u.id', 'e.sku', 'u.name', 'u.qty', 'u.price']), 'units');
    }

    public function find(int $id): ?array
    {
        $unit = $this->db()->table('laragento_unit')->find($id);

        return $unit ? ['title' => $unit->name, 'unit' => $unit, 'sku' => $this->db()->table('catalog_product_entity')->where('entity_id', $unit->product_id)->value('sku')] : null;
    }
}
