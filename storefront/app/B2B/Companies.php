<?php

namespace App\B2B;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;

/**
 * Customers of Magento who buy for one company. A customer is in one company or in none.
 *
 * $id = app(Companies::class)->create('ACME');
 * app(Companies::class)->assign($customerId, $id);   // null takes the customer out
 */
class Companies
{
    /** Any of these in STORE_ENTERPRISE needs companies */
    public const FEATURES = ['customer-prices', 'customer-catalog', 'min-order', 'company-addresses', 'payment-terms', 'order-approval'];

    /** Columns with the rules of a company => the feature they are for */
    public const RULES = ['min_order' => 'min-order', 'payment_days' => 'payment-terms', 'credit_limit' => 'payment-terms', 'approval_from' => 'order-approval'];

    public function find(int $id): ?object
    {
        return DB::table('laragento_company')->find($id);
    }

    public function idOf(string $name): ?int
    {
        return DB::table('laragento_company')->where('name', trim($name))->value('id');
    }

    public function create(string $name): int
    {
        $this->check($name);

        return (int) DB::table('laragento_company')->insertGetId(['name' => trim($name), 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function rename(int $id, string $name): void
    {
        $this->check($name, $id);
        DB::table('laragento_company')->where('id', $id)->update(['name' => trim($name)]);
    }

    /** @param array<string, float|int|null> $rules as in RULES, nothing is the general value */
    public function setRules(int $id, array $rules): void
    {
        DB::table('laragento_company')->where('id', $id)->update(array_intersect_key($rules, self::RULES));
    }

    /** With its prices, its catalog and its addresses. The customers stay, without a company */
    public function remove(int $id): void
    {
        DB::transaction(function () use ($id) {
            DB::table('laragento_price')->where(['owner' => CustomerPrices::COMPANY, 'owner_id' => $id])->delete();
            DB::table('laragento_catalog')->where(['owner' => CustomerCatalog::COMPANY, 'owner_id' => $id])->delete();
            DB::table('laragento_company_address')->where('company_id', $id)->delete();
            DB::table('laragento_company_customer')->where('company_id', $id)->delete();
            DB::table('laragento_company')->where('id', $id)->delete();
        });
    }

    public function assign(int $customer, ?int $company): void
    {
        // who comes to another company is not its supervisor
        DB::table('laragento_company_customer')->where('customer_id', $customer)->when($company, fn ($query) => $query->where('company_id', '!=', $company))->delete();
        $company && DB::table('laragento_company_customer')->insertOrIgnore(['customer_id' => $customer, 'company_id' => $company]);
    }

    /** A supervisor sees the orders of the company, adds and removes its customers */
    public function supervise(int $customer, bool $isSupervisor): void
    {
        DB::table('laragento_company_customer')->where('customer_id', $customer)->update(['is_supervisor' => $isSupervisor]);
    }

    /** The company whose supervisor it is */
    public function supervisedBy(int $customer): ?object
    {
        $company = $this->ofCustomer($customer);

        return $company?->is_supervisor ? $company : null;
    }

    public function ofCustomer(int $customer): ?object
    {
        return DB::table('laragento_company as c')->join('laragento_company_customer as m', 'm.company_id', '=', 'c.id')->where('m.customer_id', $customer)->first(['c.*', 'm.is_supervisor']);
    }

    public function customers(int $id): Collection
    {
        return DB::table('laragento_company_customer as m')->join('customer_entity as c', 'c.entity_id', '=', 'm.customer_id')->where('m.company_id', $id)
            ->orderBy('c.email')->get(['c.entity_id', 'c.email', 'c.firstname', 'c.lastname', 'm.is_supervisor']);
    }

    protected function check(string $name, int $except = 0): void
    {
        if (trim($name) === '' || str_contains($name, '@')) {
            throw new ModuleException('Write the name of the company');
        }
        if (DB::table('laragento_company')->where('name', trim($name))->where('id', '!=', $except)->exists()) {
            throw new ModuleException('There is such a company already');
        }
    }
}
