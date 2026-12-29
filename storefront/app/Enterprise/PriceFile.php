<?php

namespace App\Enterprise;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;

/**
 * Prices for customers and companies as a CSV file, such as from an ERP:
 *
 *   name,sku,qty,price
 *   anna@example.com,24-MB01,1,19.90
 *   ACME,24-MB01,10,17.50
 *   ACME,24-MB04,1,
 *
 * The name is the email of a customer or a company; on the page of one of them it is not needed. Without a price the row is removed, without
 * a quantity it is 1. What is not in the file stays. With one mistake nothing is saved. A file of Excel with ";" and "17,50" is fine too.
 */
class PriceFile
{
    private const PART = 500;

    private const MISTAKES = 10;

    /** @var string[] */
    protected array $mistakes = [];

    public function __construct(protected CustomerPrices $prices) {}

    /**
     * @param  array{string, int}|null  $owner  for all rows: ['company', 3]
     * @return array{saved: int, removed: int}
     */
    public function import(string $path, ?array $owner = null, ?string $author = null): array
    {
        $file = @fopen($path, 'r') ?: throw new ModuleException('The file cannot be read');
        try {
            $this->mistakes = [];

            return DB::transaction(function () use ($file, $owner, $author) {
                $done = ['saved' => 0, 'removed' => 0];
                foreach ($this->parts($file, $owner === null) as $rows) {
                    foreach ($this->save($rows, $owner, $author) as $what => $count) {
                        $done[$what] += $count;
                    }
                }
                $this->mistakes && throw new ModuleException(implode("\n", $this->mistakes));

                return $done;
            });
        } finally {
            fclose($file);
            $this->prices->forget();
        }
    }

    /** @return \Generator<array> lines of the same file, for a download */
    public function export(): \Generator
    {
        yield ['name', 'sku', 'qty', 'price'];
        foreach ($this->prices->list()->orderBy('id')->lazyById(1000) as $row) {
            yield [$row->name, $row->sku, (float) $row->qty, (float) $row->price];
        }
    }

    /** @return \Generator<array<int, array>> number of the line => name, sku, qty, price */
    protected function parts($file, bool $hasNames): \Generator
    {
        $first = (string) fgets($file);
        $sign = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        // Excel begins a file with an invisible mark
        $names = array_map(fn ($name) => strtolower(trim((string) $name)), str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', trim($first)), $sign, '"', ''));
        if ($missing = array_diff($hasNames ? ['name', 'sku', 'price'] : ['sku', 'price'], $names)) {
            throw new ModuleException('The first line must have the columns name, sku, qty, price; there is no '.implode(', ', $missing));
        }
        $rows = [];
        for ($line = 2; ($values = fgetcsv($file, null, $sign, '"', '')) !== false; $line++) {
            if ($values === [null] || implode('', $values) === '') {
                continue;
            }
            $row = array_map('trim', array_combine($names, array_slice(array_pad($values, count($names), ''), 0, count($names)))) + ['name' => '', 'qty' => ''];
            foreach (['qty' => '1', 'price' => ''] as $name => $empty) {
                $row[$name] = $row[$name] === '' ? $empty : str_replace(',', '.', $row[$name]);
            }
            $rows[$line] = $row;
            if (count($rows) === self::PART) {
                yield $rows;
                $rows = [];
            }
        }
        if ($rows) {
            yield $rows;
        }
    }

    protected function save(array $rows, ?array $owner, ?string $author): array
    {
        $products = $this->ids('catalog_product_entity', 'sku', 'entity_id', array_column($rows, 'sku'));
        $emails = array_filter(array_column($rows, 'name'), fn ($name) => str_contains($name, '@'));
        $customers = $owner ? [] : $this->ids('customer_entity', 'email', 'entity_id', $emails);
        $companies = $owner ? [] : $this->ids('laragento_company', 'name', 'id', array_diff(array_column($rows, 'name'), $emails));
        $save = $remove = [];
        foreach ($rows as $line => $row) {
            $isCustomer = str_contains($row['name'], '@');
            $id = $owner[1] ?? ($isCustomer ? $customers : $companies)[mb_strtolower($row['name'])] ?? null;
            $product = $products[mb_strtolower($row['sku'])] ?? null;
            $isNumber = is_numeric($row['qty']) && $row['qty'] > 0 && ($row['price'] === '' || (is_numeric($row['price']) && $row['price'] >= 0));
            if (! $id || ! $product || ! $isNumber) {
                $this->mistake($line, ! $id ? "there is no customer or company \"{$row['name']}\", or there are two" : (! $product ? "there is no product \"{$row['sku']}\"" : 'the quantity or the price is wrong'));

                continue;
            }
            $key = ['owner' => $owner[0] ?? ($isCustomer ? CustomerPrices::CUSTOMER : CustomerPrices::COMPANY), 'owner_id' => $id, 'product_id' => $product, 'qty' => (float) $row['qty']];
            $name = implode('-', $key);
            // the last one of two same rows is right
            unset($save[$name], $remove[$name]);
            $row['price'] === '' ? $remove[$name] = $key : $save[$name] = $key + ['price' => (float) $row['price'], 'author' => $author, 'updated_at' => gmdate('Y-m-d H:i:s')];
        }
        if ($this->mistakes) {
            return [];
        }
        $save && DB::table('laragento_price')->upsert(array_values($save), ['owner', 'owner_id', 'product_id', 'qty'], ['price', 'author', 'updated_at']);

        return ['saved' => count($save), 'removed' => array_sum(array_map(fn ($key) => DB::table('laragento_price')->where($key)->delete(), $remove))];
    }

    /** @return array<string, int> only what is there once */
    protected function ids(string $table, string $column, string $key, array $values): array
    {
        $found = $twice = [];
        foreach (DB::table($table)->whereIn($column, array_values(array_unique($values)))->get([$key, $column]) as $row) {
            $name = mb_strtolower($row->$column);
            isset($found[$name]) && $twice[$name] = true;
            $found[$name] = (int) $row->$key;
        }

        return array_diff_key($found, $twice);
    }

    protected function mistake(int $line, string $text): void
    {
        $count = count($this->mistakes);
        $count < self::MISTAKES ? $this->mistakes[] = "Line {$line}: {$text}" : $this->mistakes[self::MISTAKES] = '…';
    }
}
