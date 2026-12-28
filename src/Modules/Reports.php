<?php
namespace Laragento\Modules;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * What the shop sells. The numbers are read from the orders themselves, so they need no "Refresh Statistics".
 *
 * The dates are in the time of the shop and both days are included; without them it is the last 30 days.
 * The money is in the base currency. Canceled orders are left out.
 */
class Reports extends Module
{
    private const PERIODS = ['day' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y'];

    /**
     * Reports::sales('2026-12-01', '2026-12-31'), or by: 'month', 'year'. A day without orders has no row.
     *
     * @return Collection of ['period', 'orders', 'items', 'total', 'refunded', 'average']
     */
    public static function sales(
        string|DateTimeInterface|null $from = null,
        string|DateTimeInterface|null $to = null,
        string $by = 'day',
        int|string|null $store = null
    ): Collection {
        $format = self::PERIODS[$by] ?? throw new \InvalidArgumentException('The period is day, month or year');
        // The database keeps UTC. It adds up the hours and PHP knows the day of the shop, also when the clocks change.
        // Some time zones differ from UTC by a part of an hour, they need shorter pieces.
        $minutes = intdiv(Settings::now()->getOffset(), 60) % 60;
        $length = $minutes === 0 ? 13 : ($minutes % 10 === 0 ? 15 : 16);
        $time = "SUBSTR(CAST(created_at AS CHAR(19)), 1, $length)";
        $rows = static::orders($from, $to, $store)
            ->selectRaw(
                "$time AS piece, COUNT(*) AS orders, SUM(total_qty_ordered) AS items,"
                . ' SUM(base_grand_total) AS total, SUM(COALESCE(base_total_refunded, 0)) AS refunded'
            )
            ->groupByRaw($time)
            ->get();

        return $rows
            ->groupBy(static fn ($row) => static::shopTime($row->piece)->format($format))
            ->sortKeys()
            ->map(static fn (Collection $pieces, $period) => [
                'period' => (string)$period,
                'orders' => (int)$pieces->sum('orders'),
                'items' => (float)$pieces->sum('items'),
                'total' => round((float)$pieces->sum('total'), 4),
                'refunded' => round((float)$pieces->sum('refunded'), 4),
                'average' => round((float)$pieces->sum('total') / (int)$pieces->sum('orders'), 4),
            ])
            ->values();
    }

    /**
     * @return Collection of ['sku', 'name', 'qty', 'total'], the most sold first
     */
    public static function bestsellers(
        string|DateTimeInterface|null $from = null,
        string|DateTimeInterface|null $to = null,
        int $limit = 10,
        int|string|null $store = null
    ): Collection {
        return static::orders($from, $to, $store, 'o.')
            ->join('sales_order_item as i', 'i.order_id', '=', 'o.entity_id')
            // a configurable product is one row for a customer, its simple product is inside
            ->whereNull('i.parent_item_id')
            ->selectRaw(
                'i.sku, MAX(i.name) AS name, SUM(i.qty_ordered - COALESCE(i.qty_canceled, 0)) AS qty,'
                . ' SUM(i.base_row_total) AS total'
            )
            ->groupBy('i.sku')
            ->orderByDesc('qty')->orderBy('i.sku')
            ->limit($limit)
            ->get()
            ->map(static fn ($row) => [
                'sku' => $row->sku, 'name' => $row->name, 'qty' => (float)$row->qty, 'total' => (float)$row->total,
            ]);
    }

    /**
     * @return Collection of ['email', 'orders', 'total'], who paid the most is first; guests are here too
     */
    public static function customers(
        string|DateTimeInterface|null $from = null,
        string|DateTimeInterface|null $to = null,
        int $limit = 10,
        int|string|null $store = null
    ): Collection {
        return static::orders($from, $to, $store)
            ->selectRaw('customer_email AS email, COUNT(*) AS orders, SUM(base_grand_total) AS total')
            ->groupBy('customer_email')
            ->orderByDesc('total')->orderBy('customer_email')
            ->limit($limit)
            ->get()
            ->map(static fn ($row) => [
                'email' => $row->email, 'orders' => (int)$row->orders, 'total' => (float)$row->total,
            ]);
    }

    /**
     * Carts with an e-mail and products that nobody has touched for some hours
     *
     * @return Collection of ['id', 'email', 'items', 'total', 'updated_at']
     */
    public static function abandonedCarts(int $hours = 24, int $limit = 100): Collection
    {
        return static::table('quote')
            ->where('is_active', 1)
            ->where('items_count', '>', 0)
            ->whereNotNull('customer_email')
            ->where('updated_at', '<', CarbonImmutable::now('UTC')->subHours($hours)->format('Y-m-d H:i:s'))
            ->orderByDesc('updated_at')->orderByDesc('entity_id')
            ->limit($limit)
            ->get(['entity_id', 'customer_email', 'items_qty', 'base_grand_total', 'updated_at'])
            ->map(static fn ($row) => [
                'id' => (int)$row->entity_id,
                'email' => $row->customer_email,
                'items' => (float)$row->items_qty,
                'total' => (float)$row->base_grand_total,
                'updated_at' => static::shopTime($row->updated_at)->format('Y-m-d H:i:s'),
            ]);
    }

    // inside

    private static function orders(
        string|DateTimeInterface|null $from,
        string|DateTimeInterface|null $to,
        int|string|null $store,
        string $alias = ''
    ): Builder {
        $timezone = Settings::now()->getTimezone();
        $from = $from === null ? Settings::now()->subDays(29)->startOfDay() : CarbonImmutable::parse($from, $timezone);
        // "to" is a whole day if it has no time
        $isDay = is_string($to) && !str_contains($to, ':');
        $to = $to === null ? Settings::now() : CarbonImmutable::parse($to, $timezone);
        $to = $isDay ? $to->endOfDay() : $to;

        return static::table('sales_order', $alias === '' ? null : rtrim($alias, '.'))
            ->where($alias . 'state', '!=', 'canceled')
            ->where($alias . 'created_at', '>=', $from->utc()->format('Y-m-d H:i:s'))
            ->where($alias . 'created_at', '<=', $to->utc()->format('Y-m-d H:i:s'))
            ->when($store !== null, static fn (Builder $query) => $query
                ->where($alias . 'store_id', static::storeId($store)));
    }

    /**
     * "2026-12-28 10", "2026-12-28 10:3" or a whole time in UTC
     */
    private static function shopTime(string $time): CarbonImmutable
    {
        $time = substr($time, 0, 19);
        $time .= substr('0000-00-00 00:00:00', strlen($time));

        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $time, 'UTC')->setTimezone(Settings::now()->getTimezone());
    }
}
