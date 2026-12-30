<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;

/**
 * A table of the store as a CSV file, such as from an ERP. The first line has the names of the columns, in any order. What is not in the file
 * stays. With one mistake nothing is saved, and the lines with mistakes are named. A file of Excel with ";" is fine too.
 */
abstract class CsvFile
{
    protected const PART = 500;

    protected const MISTAKES = 10;

    /** @var string[] */
    protected array $mistakes = [];

    /** @return string[] */
    abstract public function columns(): array;

    /** @return string[] without these a file is wrong */
    abstract protected function required(): array;

    /**
     * @param  array<int, array<string, string>>  $rows  number of the line => values of all columns
     * @param  array{string, int}|null  $owner
     * @return array{saved?: int, removed?: int}
     */
    abstract protected function save(array $rows, ?array $owner, ?string $author): array;

    /** @return \Generator<array> lines of the same file, without the names of the columns */
    abstract protected function rows(): \Generator;

    protected function done(): void {}

    /**
     * @param  array{string, int}|null  $owner  for all rows, then the file has no column "name": ['company', 3]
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
            $this->done();
        }
    }

    /** @return \Generator<array> lines of the same file, for a download */
    public function export(): \Generator
    {
        yield $this->columns();
        yield from $this->rows();
    }

    /** @return \Generator<array<int, array>> */
    protected function parts($file, bool $hasNames): \Generator
    {
        $first = (string) fgets($file);
        $this->checkLetters($first, 1);
        $sign = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        // Excel begins a file with an invisible mark
        $names = array_map(fn ($name) => strtolower(trim((string) $name)), str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', trim($first)), $sign, '"', ''));
        $required = array_diff($this->required(), $hasNames ? [] : ['name']);
        if (array_diff($required, $names) || array_diff($names, $this->columns()) || count($names) !== count(array_unique($names))) {
            throw new ModuleException('The first line must have the names of the columns: '.implode(', ', $this->columns()));
        }
        $rows = [];
        for ($line = 2; ($values = fgetcsv($file, null, $sign, '"', '')) !== false; $line++) {
            if ($values === [null] || implode('', $values) === '') {
                continue;
            }
            $this->checkLetters(implode('', $values), $line);
            // the mark that the export puts before "=ACME" and the like
            $values = array_map(fn ($value) => preg_replace('/^\'(?=[=+\-@])/', '', (string) $value), $values);
            $rows[$line] = array_map('trim', array_combine($names, array_slice(array_pad($values, count($names), ''), 0, count($names)))) + array_fill_keys($this->columns(), '');
            if (count($rows) === static::PART) {
                yield $rows;
                $rows = [];
            }
        }
        if ($rows) {
            yield $rows;
        }
    }

    /** @return array<int, array{string, int}|null> number of the line => the customer, the company, or "everyone" for * */
    protected function owners(array $rows, ?array $owner, bool $hasEveryone = false): array
    {
        if ($owner) {
            return array_fill_keys(array_keys($rows), $owner);
        }
        $emails = array_filter(array_column($rows, 'name'), fn ($name) => str_contains($name, '@'));
        $customers = $this->ids('customer_entity', 'email', 'entity_id', $emails);
        $companies = $this->ids('laragento_company', 'name', 'id', array_diff(array_column($rows, 'name'), $emails));

        return array_map(function ($row) use ($customers, $companies, $hasEveryone) {
            if ($hasEveryone && $row['name'] === '*') {
                return [CustomerCatalog::EVERYONE, 0];
            }
            $isCustomer = str_contains($row['name'], '@');
            $id = ($isCustomer ? $customers : $companies)[mb_strtolower($row['name'])] ?? null;

            return $id ? [$isCustomer ? CustomerPrices::CUSTOMER : CustomerPrices::COMPANY, $id] : null;
        }, $rows);
    }

    /** @return array<string, int> code => ID, and nothing is all websites */
    protected function websites(): array
    {
        return ['' => 0] + DB::table('store_website')->where('website_id', '>', 0)->pluck('website_id', 'code')->map(fn ($id) => (int) $id)->all();
    }

    /** Excel saves "CSV" in the letters of Windows: the database would refuse them in the middle of the import */
    protected function checkLetters(string $text, int $line): void
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new ModuleException("Line {$line}: the file must be saved as \"CSV UTF-8\"");
        }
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
        $count < static::MISTAKES ? $this->mistakes[] = "Line {$line}: {$text}" : $this->mistakes[static::MISTAKES] = '…';
    }
}
