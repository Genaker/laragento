<?php

namespace App\Enterprise;

use App\Shop;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Events\TiersFound;
use Laragento\Modules\Cache;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Tokens;

/**
 * What a product costs for one customer or company, in the table laragento_price. For every product the price of the customer is used; when
 * there is none, the one of the company; when there is none either, the usual price of Magento. The usual price is used too when it is lower,
 * as with "Customer Group Price" of Magento, so nobody pays more than a visitor. A price of a configurable product is for all its variants.
 *
 * app(CustomerPrices::class)->save(CustomerPrices::CUSTOMER, 17, product: 24, price: 19.9);
 * app(CustomerPrices::class)->save(CustomerPrices::COMPANY, 3, product: 24, price: 17.5, qty: 10);   // from 10 pieces
 */
class CustomerPrices
{
    public const CUSTOMER = 'customer';

    public const COMPANY = 'company';

    /** @var array<string, int|null> token of the API => ID of the customer */
    protected array $tokens = [];

    /** @var array<int, array<string, int>> ID of the customer => the owners of prices, those without prices are not here */
    protected array $owners = [];

    public function __construct(protected Shop $shop, protected Tokens $magentoTokens) {}

    public function isOn(): bool
    {
        return in_array('customer-prices', config('enterprise.on'), true);
    }

    /** The page of this visitor is not for everybody of the group */
    public function isPersonal(): bool
    {
        return $this->isOn() && ($customer = $this->customer()) && $this->owners($customer);
    }

    public function found(TiersFound $found): void
    {
        $customer = $this->customer();
        if (! $customer || ! $this->owners($customer)) {
            return;
        }
        foreach (Cache::make()->each("customer-prices.{$customer}", $found->ids, fn ($ids) => $this->read($customer, $ids), isLive: true) as $product => $prices) {
            foreach ($prices as [$qty, $price]) {
                $found->add($product, $qty, $price);
            }
        }
    }

    /** @param string $owner "customer" or "company" */
    public function save(string $owner, int $id, int $product, float $price, float $qty = 1, ?string $author = null): void
    {
        if ($price < 0 || $qty <= 0 || ! in_array($owner, [self::CUSTOMER, self::COMPANY], true)) {
            throw new ModuleException('The price or the quantity is wrong');
        }
        DB::table('laragento_price')->updateOrInsert(['owner' => $owner, 'owner_id' => $id, 'product_id' => $product, 'qty' => $qty],
            ['price' => $price, 'author' => $author, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->forget();
    }

    public function remove(int $id): void
    {
        DB::table('laragento_price')->where('id', $id)->delete();
        $this->forget();
    }

    /** After a change of prices in this request */
    public function forget(): void
    {
        $this->owners = [];
    }

    /** With the names of the customers, companies and products, for the admin panel. What is deleted in Magento is not here */
    public function list(): Builder
    {
        // the texts of Magento and ours can have different collations, and MySQL does not put them into one column
        $text = fn (string $name) => DB::raw(DB::getDriverName() === 'pgsql' ? "o.{$name} as name" : "convert(o.{$name} using utf8mb4) collate utf8mb4_unicode_ci as name");
        $prices = fn (string $owner, string $table, string $key, string $name) => DB::table('laragento_price as p')->join("{$table} as o", "o.{$key}", '=', 'p.owner_id')
            ->join('catalog_product_entity as e', 'e.entity_id', '=', 'p.product_id')->where('p.owner', $owner)
            ->select(['p.id', 'p.owner', 'p.owner_id', $text($name), 'p.product_id', 'e.sku', 'p.qty', 'p.price', 'p.author', 'p.updated_at']);

        return DB::query()->fromSub($prices(self::CUSTOMER, 'customer_entity', 'entity_id', 'email')->unionAll($prices(self::COMPANY, 'laragento_company', 'id', 'name')), 'prices');
    }

    /** The one who is logged in here, or in the API with a token */
    protected function customer(): ?int
    {
        $token = app(Request::class)->bearerToken();
        if ($token !== null) {
            return $this->tokens[$token] ??= $this->magentoTokens->customer($token)?->entity_id;
        }

        return $this->shop->customer()?->entity_id;
    }

    /** @return array<string, int> "customer" and "company" => ID, only if there are prices */
    protected function owners(int $customer): array
    {
        return $this->owners[$customer] ??= DB::table('laragento_price as p')->leftJoin('laragento_company_customer as m', 'm.customer_id', '=', DB::raw($customer))
            ->where(fn ($query) => $query->where('p.owner', self::CUSTOMER)->where('p.owner_id', $customer))
            ->orWhere(fn ($query) => $query->where('p.owner', self::COMPANY)->whereColumn('p.owner_id', 'm.company_id'))
            ->distinct()->pluck('p.owner_id', 'p.owner')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, array> ID of the product => [quantity, price] */
    protected function read(int $customer, array $ids): array
    {
        $found = [];
        foreach ([self::CUSTOMER, self::COMPANY] as $owner) {
            $id = $this->owners($customer)[$owner] ?? null;
            // the company is asked only about what has no price for the customer
            $missing = array_values(array_diff($ids, array_keys($found)));
            $found += $id && $missing ? $this->ofOwner($owner, $id, $missing) : [];
        }

        return $found;
    }

    protected function ofOwner(string $owner, int $id, array $ids): array
    {
        $prices = DB::table('laragento_price as p')->where('p.owner', $owner)->where('p.owner_id', $id);
        // of the configurable products first: the own price of a variant replaces it
        $rows = (clone $prices)->join('catalog_product_super_link as l', 'l.parent_id', '=', 'p.product_id')->whereIntegerInRaw('l.product_id', $ids)
            ->orderByDesc('p.price')->get(['l.product_id', 'p.qty', 'p.price'])
            ->concat($prices->whereIntegerInRaw('p.product_id', $ids)->get(['p.product_id', 'p.qty', 'p.price']));
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row->product_id][] = [(float) $row->qty, (float) $row->price];
        }

        return $found;
    }
}
