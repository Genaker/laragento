<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;

/**
 * Units of sale, as a CSV file:
 *
 *   sku,unit,qty,price
 *   24-MB01,Box,12,30.00
 *   24-MB01,Pallet,480,
 *   24-MB04,Box,,
 *
 * The price is of one piece in the base currency, and without it the usual one is used. Without a quantity the unit is removed.
 */
class UnitFile extends CsvFile
{
    public function __construct(protected Units $units) {}

    public function columns(): array
    {
        return ['sku', 'unit', 'qty', 'price'];
    }

    protected function required(): array
    {
        return ['sku', 'unit', 'qty'];
    }

    protected function rows(): \Generator
    {
        foreach (DB::table('laragento_unit as u')->join('catalog_product_entity as e', 'e.entity_id', '=', 'u.product_id')->orderBy('e.sku')->orderBy('u.qty')->select(['e.sku', 'u.name', 'u.qty', 'u.price'])->cursor() as $row) {
            yield [$row->sku, $row->name, (float) $row->qty, $row->price === null ? null : (float) $row->price];
        }
    }

    protected function save(array $rows, ?array $owner, ?string $author): array
    {
        $products = $this->ids('catalog_product_entity', 'sku', 'entity_id', array_column($rows, 'sku'));
        $done = ['saved' => 0, 'removed' => 0];
        foreach ($rows as $line => $row) {
            $product = $products[mb_strtolower($row['sku'])] ?? null;
            [$qty, $price] = array_map(fn ($value) => str_replace(',', '.', $value), [$row['qty'], $row['price']]);
            $mistake = match (true) {
                ! $product => "there is no product \"{$row['sku']}\"",
                $row['unit'] === '' || mb_strlen($row['unit']) > 100 => 'write the name of the unit',
                $qty !== '' && (! is_numeric($qty) || $qty <= 0) => 'the quantity is wrong',
                $price !== '' && (! is_numeric($price) || $price < 0) => 'the price is wrong',
                default => null,
            };
            if ($mistake) {
                $this->mistake($line, $mistake);
            } elseif ($qty === '') {
                $this->units->remove($product, $row['unit']);
                $done['removed']++;
            } else {
                $this->units->save($product, $row['unit'], (float) $qty, $price === '' ? null : (float) $price);
                $done['saved']++;
            }
        }

        return $done;
    }
}
