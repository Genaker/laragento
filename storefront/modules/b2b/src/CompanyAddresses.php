<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;
use Laragento\Events\AddressesFound;
use Laragento\Modules\Addresses;

/**
 * Addresses of a company, such as its offices and warehouses. All its customers choose from them at the checkout, next to the own address
 * book. An admin and the supervisors of the company change them.
 */
class CompanyAddresses
{
    private const FIELDS = ['firstname', 'lastname', 'company', 'street', 'city', 'region_id', 'region', 'postcode', 'country_id', 'telephone'];

    public function __construct(protected Companies $companies, protected Addresses $addresses) {}

    /** @return array[] with 'id' and the fields of an address */
    public function list(int $company): array
    {
        return DB::table('laragento_company_address')->where('company_id', $company)->orderBy('id')->get(['id', ...self::FIELDS])->map(fn ($row) => (array) $row)->all();
    }

    public function add(int $company, array $address): void
    {
        // the name is not needed here, so the check gets another one
        $empty = array_filter(['firstname', 'lastname'], fn ($name) => ! is_scalar($address[$name] ?? null) || trim((string) $address[$name]) === '');
        $fields = $this->addresses->check(array_fill_keys($empty, '-') + $address);
        DB::table('laragento_company_address')->insert(array_fill_keys($empty, null) + $fields + ['company_id' => $company]);
    }

    public function remove(int $company, int $id): void
    {
        DB::table('laragento_company_address')->where(['id' => $id, 'company_id' => $company])->delete();
    }

    public function found(AddressesFound $found): void
    {
        $company = $this->companies->ofCustomer((int) $found->customer->entity_id);
        foreach ($company ? $this->list($company->id) : [] as $address) {
            $found->addresses[] = ['id' => "company-{$address['id']}", 'firstname' => $address['firstname'] ?? $found->customer->firstname, 'lastname' => $address['lastname'] ?? $found->customer->lastname,
                'company' => $address['company'] ?? $company->name, 'is_billing' => false, 'is_shipping' => false] + $address;
        }
    }
}
