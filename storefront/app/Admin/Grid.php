<?php

namespace App\Admin;

use App\Pictures;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Laragento\Models\Store;
use Laragento\Modules\Currencies;
use Laragento\Modules\Products;
use Laragento\Modules\Settings;

/**
 * A table of the panel: which rows and which fields. The fields are described as in the module Mage Grid for Magento
 * (https://github.com/Genaker/magento_gridjs), and the table in the browser is the same Grid.js.
 *
 * A field is a label, or an array:
 * - label, hidden, filter, sortable: as in Mage Grid; the last two are true without a word
 * - element: text, select or multiselect, with "options" [value => label]
 * - type: text, number, datetime, picture (a file of a product), or price with the field of its currency in "currency"
 * - tones: [value => color] shows the value as a button of that color, see the component badge
 * - filter_index: the column in the database when it has another name: "g.customer_group_code"
 */
abstract class Grid
{
    public const SIZES = [20, 50, 100, 200];

    /** The counting stops here: a count of millions of rows is slow. The page says "more than" then */
    protected int $countLimit = 100000;

    /** The column that is different in every row */
    protected string $key = 'entity_id';

    protected ?array $prepared = null;

    abstract public function title(): string;

    /** Who may see the list, from acl.xml of Magento */
    abstract public function resource(): string;

    /** @return array name => label, or name => [label, type, ...] */
    abstract protected function describe(): array;

    /** Selects all fields by their names */
    abstract protected function query(): Builder;

    /** @return array for the template admin.{name}, null when there is no such ID */
    abstract public function find(int $id): ?array;

    /** Who may open one row */
    public function resourceOfRow(): string
    {
        return $this->resource();
    }

    public function fields(): array
    {
        return $this->prepared ??= array_map(fn ($field) => (is_array($field) ? $field : ['label' => $field])
            + ['type' => 'text', 'element' => 'text', 'options' => [], 'tones' => [], 'hidden' => false, 'filter' => true, 'sortable' => true], $this->describe());
    }

    /**
     * One page of the table
     *
     * @param  array  $params  filter, page, pageSize, sortField, sortOrder
     * @return array{data: array, total: int, totalIsLimited: bool} every row has its ID and then the fields as texts
     */
    public function data(array $params): array
    {
        $text = fn (string $name) => is_scalar($params[$name] ?? null) ? (string) $params[$name] : '';
        $query = $this->query();
        $this->filter($query, is_array($params['filter'] ?? null) ? $params['filter'] : []);
        $total = $this->count($query);
        $this->sort($query, $text('sortField'), $text('sortOrder'));
        $size = min(max(self::SIZES), max(1, (int) $text('pageSize') ?: self::SIZES[0]));
        $rows = $query->forPage(max(1, (int) $text('page')), $size)->get();

        return [
            'data' => $rows->map(fn ($row) => $this->cells((array) $row))->all(),
            'total' => min($total, $this->countLimit), 'totalIsLimited' => $total > $this->countLimit,
        ];
    }

    protected function filter(Builder $query, array $filters): void
    {
        foreach (array_intersect_key($filters, $this->fields()) as $name => $value) {
            $field = $this->fields()[$name];
            if (! $field['filter']) {
                continue;
            }
            if ($field['options']) {
                $values = array_filter((array) $value, 'is_scalar');
                $values && $query->whereIn($this->column($name), array_intersect(array_keys($field['options']), $values));
            } elseif (is_scalar($value)) {
                (new Filter)->apply($query, $this->column($name), $field['type'], (string) $value);
            }
        }
    }

    protected function sort(Builder $query, string $name, string $order): void
    {
        if ($this->fields()[$name]['sortable'] ?? false) {
            $query->orderBy($this->column($name), $order === 'desc' ? 'desc' : 'asc');
        }
        // the newest first; rows with equal values keep their places, else they jump between the pages
        $query->orderByDesc($this->column($this->key));
    }

    protected function count(Builder $query): int
    {
        return $this->db()->query()->fromSub((clone $query)->select($this->column($this->key))->limit($this->countLimit + 1), 'counted')->count();
    }

    /** @return array<string, string> the text in the cell => its color */
    public function tonesOf(string $name): array
    {
        $field = $this->fields()[$name];

        return array_combine(array_map(fn ($value) => (string) ($field['options'][$value] ?? $value), array_keys($field['tones'])), $field['tones']);
    }

    protected function column(string $name): string
    {
        return $this->fields()[$name]['filter_index'] ?? $name;
    }

    protected function cells(array $row): array
    {
        $cells = ['id' => (int) $row[$this->key]];
        foreach ($this->fields() as $name => $field) {
            $cells[$name] = $this->cell($row[$name] ?? null, $field, $row);
        }

        return $cells;
    }

    protected function cell(mixed $value, array $field, array $row): string
    {
        return match (true) {
            $value === null || $value === '' => '',
            isset($field['options'][$value]) => (string) $field['options'][$value],
            $field['type'] === 'price' => static::money((float) $value, isset($field['currency']) ? $row[$field['currency']] : null),
            $field['type'] === 'picture' => (string) app(Pictures::class)->url(Products::make()->image((string) $value), width: 160),
            $field['type'] === 'number' => (string) (float) $value,
            $field['type'] === 'datetime' => static::time((string) $value),
            default => static::text((string) $value),
        };
    }

    public static function money(float $sum, ?string $currency = null): string
    {
        return Currencies::make()->format($sum, $currency ?: Currencies::make()->base(), str_replace('-', '_', app()->getLocale()));
    }

    /** Names of products may have &trade; and other letters of HTML. The page escapes the text again */
    public static function text(?string $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES);
    }

    /** Magento keeps UTC, people see the time of the shop */
    public static function time(?string $utc): string
    {
        return $utc ? (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(Settings::make()->now()->getTimezone())->format('Y-m-d H:i') : '';
    }

    protected function db(): Connection
    {
        return (new Store)->getConnection();
    }

    /** @return array ID => name, for a filter */
    protected function stores(): array
    {
        return $this->db()->table('store')->where('store_id', '>', 0)->orderBy('store_id')->pluck('name', 'store_id')->all();
    }
}
