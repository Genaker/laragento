<?php

namespace App\Enterprise;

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

    /** With its prices. The customers stay, without a company */
    public function remove(int $id): void
    {
        DB::transaction(function () use ($id) {
            DB::table('laragento_price')->where(['owner' => CustomerPrices::COMPANY, 'owner_id' => $id])->delete();
            DB::table('laragento_company_customer')->where('company_id', $id)->delete();
            DB::table('laragento_company')->where('id', $id)->delete();
        });
    }

    public function assign(int $customer, ?int $company): void
    {
        $company
            ? DB::table('laragento_company_customer')->updateOrInsert(['customer_id' => $customer], ['company_id' => $company])
            : DB::table('laragento_company_customer')->where('customer_id', $customer)->delete();
    }

    public function ofCustomer(int $customer): ?object
    {
        return DB::table('laragento_company as c')->join('laragento_company_customer as m', 'm.company_id', '=', 'c.id')->where('m.customer_id', $customer)->first(['c.*']);
    }

    public function customers(int $id): Collection
    {
        return DB::table('laragento_company_customer as m')->join('customer_entity as c', 'c.entity_id', '=', 'm.customer_id')->where('m.company_id', $id)
            ->orderBy('c.email')->get(['c.entity_id', 'c.email', 'c.firstname', 'c.lastname']);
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
