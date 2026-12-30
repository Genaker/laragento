<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;

/**
 * Prices for customers and companies as a CSV file, such as from an ERP:
 *
 *   name,sku,basket,qty,price,discount
 *   anna@example.com,24-MB01,,1,19.90,
 *   ACME,24-MB01,,10,17.50,
 *   ACME,,Bags,1,,15
 *   ACME,*,,1,,10
 *   ACME,24-MB04,,1,,
 *
 * The columns from and to are the first and the last day of a price: 2027-01-01.
 *
 * The name is the email of a customer or a company; on the page of one of them it is not needed. The SKU * is all products. A discount is in
 * percent. Without a price and a discount the row is removed, without a quantity it is 1. The columns basket, qty, price and discount can be
 * left out. What is not in the file stays. With one mistake nothing is saved. A file of Excel with ";" and "17,50" is fine too.
 */
class PriceFile extends CsvFile
{
    public function __construct(protected CustomerPrices $prices) {}

    public function columns(): array
    {
        return ['name', 'sku', 'basket', 'qty', 'price', 'discount', 'website', 'from', 'to'];
    }

    protected function required(): array
    {
        return ['name'];
    }

    protected function done(): void
    {
        $this->prices->forget();
    }

    protected function rows(): \Generator
    {
        foreach ($this->prices->list()->orderBy('id')->lazyById(1000) as $row) {
            yield [$row->name, $row->scope === CustomerPrices::ALL ? '*' : $row->sku, $row->basket, (float) $row->qty, $row->price === null ? null : (float) $row->price, $row->percent === null ? null : (float) $row->percent, $row->website,
                $row->from_date === CustomerPrices::ALWAYS[0] ? null : $row->from_date, $row->to_date === CustomerPrices::ALWAYS[1] ? null : $row->to_date];
        }
    }

    protected function save(array $rows, ?array $owner, ?string $author): array
    {
        $products = $this->ids('catalog_product_entity', 'sku', 'entity_id', array_column($rows, 'sku'));
        $baskets = $this->ids('laragento_basket', 'name', 'id', array_column($rows, 'basket'));
        $owners = $this->owners($rows, $owner);
        $websites = $this->websites();
        $save = $remove = [];
        foreach ($rows as $line => $row) {
            foreach (['qty' => '1', 'price' => '', 'discount' => ''] as $name => $empty) {
                $row[$name] = $row[$name] === '' ? $empty : str_replace(',', '.', $row[$name]);
            }
            [$scope, $target] = match (true) {
                $row['sku'] === '*' && $row['basket'] === '' => [CustomerPrices::ALL, 0],
                $row['basket'] === '' => [CustomerPrices::PRODUCT, $products[mb_strtolower($row['sku'])] ?? null],
                $row['sku'] === '' => [CustomerPrices::BASKET, $baskets[mb_strtolower($row['basket'])] ?? null],
                default => [null, null],
            };
            $mistake = match (true) {
                ! $owners[$line] => "there is no customer or company \"{$row['name']}\", or there are two",
                ! $scope => 'only one of the SKU and the basket can be there',
                $target === null => $scope === CustomerPrices::BASKET ? "there is no basket \"{$row['basket']}\"" : "there is no product \"{$row['sku']}\"",
                ! $this->isNumber($row, $scope) => 'the quantity, the price or the discount is wrong',
                ! $this->isPeriod($row) => 'the days must be like 2027-01-31, the first one before the last one',
                ! isset($websites[$row['website']]) => "there is no website \"{$row['website']}\"",
                default => null,
            };
            if ($mistake) {
                $this->mistake($line, $mistake);

                continue;
            }
            $key = ['owner' => $owners[$line][0], 'owner_id' => $owners[$line][1], 'website_id' => $websites[$row['website']], 'scope' => $scope, 'target_id' => $target, 'qty' => (float) $row['qty'],
                'from_date' => $row['from'] ?: CustomerPrices::ALWAYS[0], 'to_date' => $row['to'] ?: CustomerPrices::ALWAYS[1]];
            $name = implode('|', $key);
            // the last one of two same rows is right
            unset($save[$name], $remove[$name]);
            $row['price'] === '' && $row['discount'] === '' ? $remove[$name] = $key : $save[$name] = $key + [
                'price' => $this->number($row['price']), 'percent' => $this->number($row['discount']), 'author' => $author, 'updated_at' => gmdate('Y-m-d H:i:s'),
            ];
        }
        if ($this->mistakes) {
            return [];
        }
        $save && DB::table('laragento_price')->upsert(array_values($save), ['owner', 'owner_id', 'website_id', 'scope', 'target_id', 'qty', 'from_date', 'to_date'], ['price', 'percent', 'author', 'updated_at']);

        return ['saved' => count($save), 'removed' => array_sum(array_map(fn ($key) => DB::table('laragento_price')->where($key)->delete(), $remove))];
    }

    protected function isPeriod(array $row): bool
    {
        foreach ([$row['from'], $row['to']] as $day) {
            if ($day !== '' && ! (($date = date_create_immutable_from_format('!Y-m-d', $day)) && $date->format('Y-m-d') === $day)) {
                return false;
            }
        }

        return $row['from'] === '' || $row['to'] === '' || $row['from'] <= $row['to'];
    }

    protected function isNumber(array $row, string $scope): bool
    {
        foreach (['qty', 'price', 'discount'] as $name) {
            if ($row[$name] !== '' && ! is_numeric($row[$name])) {
                return false;
            }
        }

        return $row['price'] === '' && $row['discount'] === '' ? $row['qty'] > 0
            : $this->prices->isRight($scope, (float) $row['qty'], $this->number($row['price']), $this->number($row['discount']));
    }

    protected function number(string $text): ?float
    {
        return $text === '' ? null : (float) $text;
    }
}
