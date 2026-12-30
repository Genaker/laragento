<?php

namespace App\B2B;

use App\Features;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laragento\Events\TiersFound;
use Laragento\Modules\Cache;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Settings;

/**
 * What products cost for one customer or company, in the table laragento_price. A row is a fixed price or a discount in percent, for one
 * product, for a basket of products or for all of them, from a quantity.
 *
 * For a quantity the nearest row is used: of the customer before the company, and of each of them for the product, then for the basket, then
 * for all. The usual price of Magento is used when there is no row, and also when it is lower, so nobody pays more than a visitor. A row of a
 * configurable product is for all its variants. A company can use the prices of another one, "prices_from", where it has none of its own; those of a third one are not looked for. A row of one website replaces the one of all websites with the same quantity.
 * A discount is taken from the usual price, not from the special one. A row with dates replaces the same one without them on these days, it is not a discount on top of it; then the other one is back.
 *
 * $prices->save(CustomerPrices::CUSTOMER, 17, CustomerPrices::PRODUCT, 24, price: 19.9);
 * $prices->save(CustomerPrices::COMPANY, 3, CustomerPrices::BASKET, 7, percent: 15, qty: 10);   // from 10 pieces
 * $prices->save(CustomerPrices::COMPANY, 3, CustomerPrices::ALL, percent: 10);
 * $prices->save(CustomerPrices::COMPANY, 3, CustomerPrices::ALL, percent: 20, from: '2027-01-01', to: '2027-01-07');   // and 10% again on the 8th
 */
class CustomerPrices
{
    public const CUSTOMER = 'customer';

    public const COMPANY = 'company';

    public const PRODUCT = 'product';

    public const BASKET = 'basket';

    public const ALL = 'all';

    /** Without a first or a last day */
    public const ALWAYS = ['1970-01-01', '9999-12-31'];

    /** @var array<int, array<int, array{string, int}>> ID of the customer => the owners of prices, those without prices are not here */
    protected array $owners = [];

    public function __construct(protected Buyer $buyer, protected Baskets $baskets) {}

    public function isOn(): bool
    {
        return app(Features::class)->isOn('customer-prices');
    }

    /** The page of this visitor is not for everybody of the group */
    public function isPersonal(): bool
    {
        return $this->isOn() && ($customer = $this->buyer->customer()) && $this->owners($customer);
    }

    public function found(TiersFound $found): void
    {
        $customer = $this->buyer->customer();
        if (! $customer || ! $this->owners($customer)) {
            return;
        }
        foreach (Cache::make()->each("customer-prices.{$customer}.{$found->website}.{$this->today()}", $found->ids, fn ($ids) => $this->read($customer, $ids, $found->website), isLive: true) as $product => $prices) {
            foreach ($prices as [$qty, $price, $percent]) {
                $found->add($product, $qty, $price, $percent);
            }
        }
    }

    /** Give a price or a percent */
    public function save(
        string $owner, int $id, string $scope, int $target = 0, ?float $price = null, ?float $percent = null, float $qty = 1, ?string $author = null, int $website = 0,
        ?string $from = null, ?string $to = null
    ): void {
        [$from, $to] = [$from ?: self::ALWAYS[0], $to ?: self::ALWAYS[1]];
        if (! in_array($owner, [self::CUSTOMER, self::COMPANY], true) || ! in_array($scope, [self::PRODUCT, self::BASKET, self::ALL], true) || ! $this->isRight($scope, $qty, $price, $percent) || $from > $to) {
            throw new ModuleException('The price, the discount or the quantity is wrong');
        }
        DB::table('laragento_price')->updateOrInsert(['owner' => $owner, 'owner_id' => $id, 'website_id' => $website, 'scope' => $scope, 'target_id' => $scope === self::ALL ? 0 : $target, 'qty' => $qty, 'from_date' => $from, 'to_date' => $to],
            ['price' => $price, 'percent' => $percent, 'author' => $author, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->forget();
    }

    /** One of the price and the percent; the same price for the whole catalog is surely a mistake */
    public function isRight(string $scope, float $qty, ?float $price, ?float $percent): bool
    {
        return $qty > 0 && ($price === null) !== ($percent === null)
            && ($price === null || ($price >= 0 && $scope !== self::ALL)) && ($percent === null || ($percent > 0 && $percent <= 100));
    }

    public function remove(int $id): void
    {
        DB::table('laragento_price')->where('id', $id)->delete();
        $this->forget();
    }

    /** The day in the time zone of the store, as for special prices */
    public function today(): string
    {
        return now(Settings::make()->get('general/locale/timezone', 'UTC'))->toDateString();
    }

    /** After a change of prices in this request */
    public function forget(): void
    {
        $this->owners = [];
    }

    /** With the names of the customers, companies, products and baskets, for the admin panel. What is deleted in Magento is not here */
    public function list(): Builder
    {
        // the texts of Magento and ours can have different collations, and MySQL does not put them into one column
        $text = fn (string $name) => DB::raw(DB::getDriverName() === 'pgsql' ? "o.{$name} as name" : "convert(o.{$name} using utf8mb4) collate utf8mb4_unicode_ci as name");
        $prices = fn (string $owner, string $table, string $key, string $name) => DB::table('laragento_price as p')->join("{$table} as o", "o.{$key}", '=', 'p.owner_id')
            ->leftJoin('catalog_product_entity as e', fn ($join) => $join->on('e.entity_id', '=', 'p.target_id')->where('p.scope', self::PRODUCT))
            ->leftJoin('laragento_basket as b', fn ($join) => $join->on('b.id', '=', 'p.target_id')->where('p.scope', self::BASKET))
            ->leftJoin('store_website as w', fn ($join) => $join->on('w.website_id', '=', 'p.website_id')->where('p.website_id', '>', 0))
            ->where('p.owner', $owner)->where(fn ($query) => $query->where('p.scope', self::ALL)->orWhereNotNull('e.entity_id')->orWhereNotNull('b.id'))
            ->select(['p.id', 'p.owner', 'p.owner_id', $text($name), 'p.website_id', 'w.code as website', 'p.scope', 'p.target_id', 'e.sku', 'b.name as basket', 'p.qty', 'p.price', 'p.percent', 'p.from_date', 'p.to_date', 'p.author', 'p.updated_at']);

        return DB::query()->fromSub($prices(self::CUSTOMER, 'customer_entity', 'entity_id', 'email')->unionAll($prices(self::COMPANY, 'laragento_company', 'id', 'name')), 'prices');
    }

    /** @return array<int, array{string, int}> from the nearest to the farthest, only those with prices */
    protected function owners(int $customer): array
    {
        return $this->owners[$customer] ??= DB::table('laragento_price as p')->leftJoin('laragento_company_customer as m', 'm.customer_id', '=', DB::raw($customer))->leftJoin('laragento_company as c', 'c.id', '=', 'm.company_id')
            ->where(fn ($query) => $query->where('p.owner', self::CUSTOMER)->where('p.owner_id', $customer))
            ->orWhere(fn ($query) => $query->where('p.owner', self::COMPANY)->where(fn ($one) => $one->whereColumn('p.owner_id', 'c.id')->orWhereColumn('p.owner_id', 'c.prices_from')))
            ->distinct()->get(['p.owner', 'p.owner_id', 'c.id as company'])
            ->sortBy(fn ($row) => $row->owner === self::CUSTOMER ? 0 : ((int) $row->owner_id === (int) $row->company ? 1 : 2))->map(fn ($row) => [$row->owner, (int) $row->owner_id])->values()->all();
    }

    /** @return array<int, array> ID of the product => [quantity, price, percent] */
    protected function read(int $customer, array $ids, int $website): array
    {
        $parents = [];
        foreach (DB::table('catalog_product_super_link')->whereIntegerInRaw('product_id', $ids)->get(['product_id', 'parent_id']) as $row) {
            $parents[(int) $row->product_id][] = (int) $row->parent_id;
        }
        $all = array_values(array_unique([...$ids, ...array_merge([], ...array_values($parents))]));
        $baskets = $this->baskets->ofProducts($all);
        $rows = $this->rows($this->owners($customer), $all, array_values(array_unique(array_merge([], ...array_values($baskets)))), $website);
        $found = [];
        foreach ($ids as $id) {
            $parent = $parents[$id] ?? [];
            $in = array_merge($baskets[$id] ?? [], ...array_map(fn ($one) => $baskets[$one] ?? [], $parent));
            $levels = [];
            foreach ($this->owners($customer) as [$owner, $ownerId]) {
                // the variant, its configurable product, the baskets of both, everything
                foreach ([[self::PRODUCT, [$id]], [self::PRODUCT, $parent], [self::BASKET, array_unique($in)], [self::ALL, [0]]] as [$scope, $targets]) {
                    $levels[] = array_merge([], ...array_map(fn ($target) => array_values($rows["{$owner}-{$ownerId}-{$scope}-{$target}"] ?? []), $targets));
                }
            }
            if ($tiers = $this->nearest($levels)) {
                $found[$id] = $tiers;
            }
        }

        return $found;
    }

    /** From the nearest level to the farthest: each one is only for the smaller quantities, for which the ones before it have nothing */
    protected function nearest(array $levels): array
    {
        $tiers = [];
        $from = INF;
        foreach ($levels as $level) {
            $level = array_filter($level, fn ($row) => $row[0] < $from);
            $tiers = [...$tiers, ...array_values($level)];
            $from = min([$from, ...array_column($level, 0)]);
        }

        return $tiers;
    }

    /** @return array<string, array> "company-3-basket-7" => quantity => [quantity, price, percent] */
    protected function rows(array $owners, array $products, array $baskets, int $website): array
    {
        $found = [];
        $rows = DB::table('laragento_price')->whereIn('website_id', [0, $website])->where('from_date', '<=', $this->today())->where('to_date', '>=', $this->today())
            ->orderBy('from_date')->orderByDesc('to_date')->orderBy('website_id')->where(function ($query) use ($owners) {
                foreach ($owners as [$owner, $id]) {
                    $query->orWhere(fn ($one) => $one->where('owner', $owner)->where('owner_id', $id));
                }
            })->where(fn ($query) => $query->where('scope', self::ALL)
            ->orWhere(fn ($one) => $one->where('scope', self::PRODUCT)->whereIntegerInRaw('target_id', $products))
            ->orWhere(fn ($one) => $one->where('scope', self::BASKET)->whereIntegerInRaw('target_id', $baskets)));
        foreach ($rows->get(['owner', 'owner_id', 'scope', 'target_id', 'qty', 'price', 'percent']) as $row) {
            // the last one is right: with dates after the one without them, of the website after the one of all websites
            $found["{$row->owner}-{$row->owner_id}-{$row->scope}-{$row->target_id}"][(string) (float) $row->qty] = [(float) $row->qty, $row->price === null ? null : (float) $row->price, $row->percent === null ? null : (float) $row->percent];
        }

        return $found;
    }
}
