<?php

namespace Laragento\B2B;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Modules\ModuleException;
use Laragento\ShoppingLists\SharingAsked;

/**
 * Customers of Magento who buy for one company. A customer is in one company or in none.
 *
 * $id = app(Companies::class)->create('ACME');
 * app(Companies::class)->assign($customerId, $id);   // null takes the customer out
 */
class Companies
{
    /** Any of these in STORE_ENTERPRISE needs companies */
    public const FEATURES = ['customer-prices', 'customer-catalog', 'min-order', 'company-addresses', 'payment-terms', 'order-approval', 'company-methods', 'shared-lists'];

    /** Columns with the rules of a company => the feature they are for */
    public const RULES = ['min_order' => 'min-order', 'payment_days' => 'payment-terms', 'credit_limit' => 'payment-terms', 'approval_from' => 'order-approval',
        'payments' => 'company-methods', 'deliveries' => 'company-methods', 'prices_from' => 'customer-prices'];

    /** @var array<int, object|null> ID of the customer => its company, for one visit: prices, addresses, payments and deliveries all ask for it */
    protected array $known = [];

    public function find(int $id): ?object
    {
        return DB::table('laragento_company')->find($id);
    }

    /** For the list under the field of a company. @return string[] */
    public function names(int $limit = 1000): array
    {
        return DB::table('laragento_company')->orderBy('name')->limit($limit)->pluck('name')->all();
    }

    public function idOf(string $name): ?int
    {
        // "Acme" is "ACME" in MySQL, so everywhere
        return DB::table('laragento_company')->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->orderBy('id')->value('id');
    }

    public function create(string $name): int
    {
        $this->check($name);

        return (int) DB::table('laragento_company')->insertGetId(['name' => trim($name), 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function rename(int $id, string $name): void
    {
        $this->check($name, $id);
        $this->known = [];
        DB::table('laragento_company')->where('id', $id)->update(['name' => trim($name)]);
    }

    /** @param array<string, float|int|string|null> $rules as in RULES, nothing is the general value */
    public function setRules(int $id, array $rules): void
    {
        $this->known = [];
        DB::table('laragento_company')->where('id', $id)->update(array_intersect_key($rules, self::RULES));
    }

    /** With its prices, its catalog and its addresses. The customers stay, without a company */
    public function remove(int $id): void
    {
        $this->known = [];
        DB::transaction(function () use ($id) {
            DB::table('laragento_price')->where(['owner' => CustomerPrices::COMPANY, 'owner_id' => $id])->delete();
            DB::table('laragento_catalog')->where(['owner' => CustomerCatalog::COMPANY, 'owner_id' => $id])->delete();
            DB::table('laragento_company_address')->where('company_id', $id)->delete();
            DB::table('laragento_company_customer')->where('company_id', $id)->delete();
            DB::table('laragento_company_order')->where('company_id', $id)->delete();
            DB::table('laragento_company')->where('prices_from', $id)->update(['prices_from' => null]);
            DB::table('laragento_company')->where('id', $id)->delete();
        });
    }

    public function assign(int $customer, ?int $company): void
    {
        $this->known = [];
        // who comes to another company is a buyer there
        DB::table('laragento_company_customer')->where('customer_id', $customer)->when($company, fn ($query) => $query->where('company_id', '!=', $company))->delete();
        $company && DB::table('laragento_company_customer')->insertOrIgnore(['customer_id' => $customer, 'company_id' => $company]);
    }

    public function setRole(int $customer, Role $role): void
    {
        $this->known = [];
        DB::table('laragento_company_customer')->where('customer_id', $customer)->update(['role' => $role->value]);
    }

    /** With the role of this customer in it */
    public function ofCustomer(int $customer): ?object
    {
        return array_key_exists($customer, $this->known) ? $this->known[$customer] : $this->known[$customer] = $this->readOf($customer);
    }

    protected function readOf(int $customer): ?object
    {
        $company = DB::table('laragento_company as c')->join('laragento_company_customer as m', 'm.company_id', '=', 'c.id')->where('m.customer_id', $customer)->first(['c.*', 'm.role']);

        return $company ? $this->withRole($company) : null;
    }

    /** Who only looks makes no orders */
    public function placing(OrderPlacing $placing): void
    {
        if ($placing->cart->customer_id && $this->ofCustomer((int) $placing->cart->customer_id)?->role->canOrder() === false) {
            throw new ModuleException(__('In your company you can only look at orders, not make them.'));
        }
    }

    /** The order stays an order of this company when the customer leaves it later */
    public function placed(OrderPlaced $placed): void
    {
        $order = DB::table('sales_order')->where('increment_id', $placed->number)->orderByDesc('entity_id')->first(['entity_id', 'customer_id']);
        $company = $order?->customer_id ? $this->ofCustomer((int) $order->customer_id) : null;
        $company && DB::table('laragento_company_order')->insertOrIgnore(['order_id' => $order->entity_id, 'company_id' => $company->id]);
    }

    /** Has this customer made this order for this company? Also true for who is not in it any more */
    public function hasOrder(int $company, int $customer, string $number): bool
    {
        return DB::table('laragento_company_order as c')->join('sales_order as o', 'o.entity_id', '=', 'c.order_id')
            ->where(['c.company_id' => $company, 'o.customer_id' => $customer, 'o.increment_id' => $number])->exists();
    }

    public function customers(int $id): Collection
    {
        return DB::table('laragento_company_customer as m')->join('customer_entity as c', 'c.entity_id', '=', 'm.customer_id')->where('m.company_id', $id)
            ->orderBy('c.email')->get(['c.entity_id', 'c.email', 'c.firstname', 'c.lastname', 'm.role'])->each($this->withRole(...));
    }

    /** The colleagues see the shopping lists that are shared */
    public function sharing(SharingAsked $asked): void
    {
        $company = $this->ofCustomer($asked->customer);
        $asked->customers = [...$asked->customers, ...$company ? DB::table('laragento_company_customer')->where('company_id', $company->id)->pluck('customer_id')->map(fn ($id) => (int) $id)->all() : []];
    }

    protected function withRole(object $row): object
    {
        $row->role = Role::tryFrom($row->role) ?? Role::Buyer;

        return $row;
    }

    protected function check(string $name, int $except = 0): void
    {
        if (trim($name) === '' || str_contains($name, '@')) {
            throw new ModuleException('Write the name of the company');
        }
        if (DB::table('laragento_company')->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->where('id', '!=', $except)->exists()) {
            throw new ModuleException('There is such a company already');
        }
    }
}
