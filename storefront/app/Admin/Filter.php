<?php

namespace App\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Settings;

/**
 * What a person writes into a filter, the same as in Mage Grid:
 * a text "0000" is the beginning and "%@example.com" is anywhere; a number is 5, >100, <=20 or 10..20;
 * a date is 2026, 2026-12, 2026-12-23, >2026-12-01 or 2026-12-01..2026-12-05
 */
class Filter
{
    public function apply(Builder $query, string $column, string $type, string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }
        if ($type === 'text') {
            // big and small letters are the same in both databases
            $query->whereLike($column, str_replace('\\', '\\\\', $value).'%');

            return;
        }
        $parts = [];
        if (str_contains($value, '..')) {
            [$from, $to] = array_map(trim(...), explode('..', $value, 2));
            $parts = array_filter(['>=' => $from, '<=' => $to], fn ($one) => $one !== '');
        } else {
            preg_match('/^(>=|<=|>|<|=)?\s*(.*)$/s', $value, $found);
            $parts = [$found[1] ?: '=' => $found[2]];
        }
        foreach ($parts as $sign => $part) {
            $type === 'datetime' ? $this->time($query, $column, $sign, $part) : $this->number($query, $column, $sign, $part);
        }
    }

    protected function number(Builder $query, string $column, string $sign, string $value): void
    {
        if (! preg_match('/^-?\d{1,18}(\.\d{1,8})?$/', $value)) {
            throw new ModuleException(__('":value" is not a number. Examples: 5, >100, 10..20', ['value' => $value]));
        }
        // only digits, a dot and a minus are here. As a parameter PostgreSQL would take it for the type of the column, and 1.5 or a
        // very big number would be an error for a whole number
        $query->whereRaw($query->getGrammar()->wrap($column)." {$sign} {$value}");
    }

    protected function time(Builder $query, string $column, string $sign, string $value): void
    {
        // "2026-12" is a month and "2026-12-23" is a day, so a date is always a time from and a time until
        [$from, $until] = $this->period($value);
        match ($sign) {
            '=' => $query->where($column, '>=', $from)->where($column, '<', $until),
            '>' => $query->where($column, '>=', $until),
            '>=' => $query->where($column, '>=', $from),
            '<' => $query->where($column, '<', $from),
            '<=' => $query->where($column, '<', $until),
        };
    }

    /** @return string[] in UTC, as Magento keeps the time */
    protected function period(string $value): array
    {
        $isDate = preg_match('/^(\d{4})(?:-(\d{1,2})(?:-(\d{1,2})(?:[ T](\d{1,2})(?::(\d{2}))?)?)?)?$/', $value, $parts);
        [$year, $month, $day, $hour, $minute] = array_map('intval', array_slice($parts, 1)) + [0, 1, 1, 0, 0];
        if (! $isDate || ! checkdate($month, $day, $year) || $hour > 23 || $minute > 59) {
            throw new ModuleException(__('":value" is not a date. Examples: 2026-12, 2026-12-23, >2026-12-01, 2026-12-01..2026-12-05', ['value' => $value]));
        }
        $unit = ['year', 'month', 'day', 'hour', 'minute'][count($parts) - 2];
        $from = (new DateTimeImmutable('now', Settings::make()->now()->getTimezone()))->setDate($year, $month, $day)->setTime($hour, $minute);

        return array_map(fn ($time) => $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), [$from, $from->modify("+1 {$unit}")]);
    }
}
