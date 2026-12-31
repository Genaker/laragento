<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/** The address book of a customer, and the countries and regions for the forms */
class Addresses extends Module
{
    private const FIELDS = ['firstname', 'lastname', 'company', 'street', 'city', 'region_id', 'region', 'postcode', 'country_id', 'telephone'];

    /** @return array of the fields with 'id', 'is_billing' and 'is_shipping' for the default ones */
    public function list(CustomerEntity $customer): array
    {
        return $this->table('customer_address_entity')->where('parent_id', $customer->entity_id)->where('is_active', 1)
            ->orderBy('entity_id')->get()->map(fn ($row) => ['id' => (int) $row->entity_id]
                + array_intersect_key((array) $row, array_flip(self::FIELDS)) + [
                    'is_billing' => (int) $row->entity_id === (int) $customer->default_billing,
                    'is_shipping' => (int) $row->entity_id === (int) $customer->default_shipping,
                ])->all();
    }

    /** @return array of the address book, and of what the listeners of AddressesFound add; the ID can be a text */
    public function forOrder(CustomerEntity $customer): array
    {
        $this->tell($found = new \Laragento\Events\AddressesFound($this->list($customer), $customer));

        return $found->addresses;
    }

    /** @param int|null $id of an address of this customer to change; the first address of a customer is the default one */
    public function save(CustomerEntity $customer, array $address, ?int $id = null, bool $isDefault = false): int
    {
        $fields = $this->check($address, (int) $customer->store_id ?: null);
        if ($id !== null && ! $this->table('customer_address_entity')->where('entity_id', $id)->where('parent_id', $customer->entity_id)->exists()) {
            throw new ModuleException('There is no such address');
        }
        $id = $this->db()->transaction(function () use ($customer, $fields, $id, $isDefault) {
            $fields['updated_at'] = gmdate('Y-m-d H:i:s');
            if ($id !== null) {
                $this->table('customer_address_entity')->where('entity_id', $id)->update($fields);
            } else {
                $id = (int) $this->table('customer_address_entity')->insertGetId(
                    $fields + ['parent_id' => $customer->entity_id, 'is_active' => 1, 'created_at' => $fields['updated_at']], 'entity_id'
                );
            }
            foreach (['default_billing', 'default_shipping'] as $default) {
                if ($isDefault || ! $customer->$default) {
                    $this->table('customer_entity')->where('entity_id', $customer->entity_id)->update([$default => $id]);
                }
            }

            return $id;
        });
        $customer->refresh();

        return $id;
    }

    public function delete(CustomerEntity $customer, int $id): void
    {
        $this->table('customer_address_entity')->where('entity_id', $id)->where('parent_id', $customer->entity_id)->delete();
        foreach (['default_billing', 'default_shipping'] as $default) {
            $this->table('customer_entity')->where('entity_id', $customer->entity_id)->where($default, $id)->update([$default => null]);
        }
        $customer->refresh();
    }

    /**
     * The same rules as in the forms of Magento; the region can be its ID, its code ("CA") or its name
     *
     * @return array the fields for a table of addresses
     */
    public function check(array $address, int|string|null $store = null): array
    {
        $fields = [];
        foreach (self::FIELDS as $field) {
            $value = $address[$field] ?? null;
            $value = is_array($value) ? implode("\n", array_filter(array_map(fn ($line) => is_scalar($line) ? trim((string) $line) : '', $value), 'strlen')) : trim((string) $value);
            $fields[$field] = $value === '' ? null : mb_substr($value, 0, 255);
        }
        foreach (['firstname' => 'first name', 'lastname' => 'last name', 'street' => 'street', 'city' => 'city', 'telephone' => 'phone', 'country_id' => 'country'] as $field => $name) {
            if ($fields[$field] === null) {
                throw new ModuleException("The address needs a {$name}");
            }
        }
        $country = $fields['country_id'];
        if (! $this->table('directory_country')->where('country_id', $country)->exists() || ! $this->isAllowed($country, $store)) {
            throw new ModuleException('The shop does not deliver to this country');
        }
        if ($fields['postcode'] === null && ! in_array($country, explode(',', (string) Settings::make()->get('general/country/optional_zip_countries', null, $store)), true)) {
            throw new ModuleException('The address needs a postcode');
        }
        $wanted = $fields['region_id'] ?? $fields['region'];
        $region = $wanted === null ? null : $this->table('directory_country_region')->where('country_id', $country)
            ->where(fn ($one) => $one->when(preg_match('/^\d{1,9}$/', $wanted), fn ($id) => $id->where('region_id', $wanted),
                fn ($text) => $text->where('code', strtoupper($wanted))->orWhere('default_name', $wanted)))->first(['region_id', 'default_name']);
        if ($region === null && in_array($country, explode(',', (string) Settings::make()->get('general/region/state_required', null, $store)), true)
            && $this->table('directory_country_region')->where('country_id', $country)->exists()
        ) {
            throw new ModuleException('Choose a state or a region');
        }
        $fields['region_id'] = $region?->region_id;
        $fields['region'] = $region->default_name ?? $fields['region'];

        return $fields;
    }

    /** In the language of the store. @return array code => ['name', 'regions' => [ID => name]] */
    public function countries(int|string|null $store = null): array
    {
        $settings = Settings::make()->many(['general/locale/code', 'general/country/allow'], $store);
        $locale = $settings['general/locale/code'];
        $regions = $this->table('directory_country_region as r')
            ->leftJoin('directory_country_region_name as n', fn ($join) => $join->on('n.region_id', '=', 'r.region_id')->where('n.locale', $locale))
            ->orderBy('r.default_name')->get(['r.region_id', 'r.country_id', 'r.default_name', 'n.name'])->groupBy('country_id');
        $codes = $this->table('directory_country')->pluck('country_id')->all();
        // without a setting all countries are allowed
        if ($settings['general/country/allow']) {
            $codes = array_intersect($codes, explode(',', $settings['general/country/allow']));
        }
        // a country that is not there any more has no name, as in Magento: "AN" would be a second Curaçao
        $names = class_exists(\ResourceBundle::class) ? \ResourceBundle::create($locale, 'ICUDATA-region')?->get('Countries') : null;
        $countries = [];
        foreach ($codes as $code) {
            if ($names && $names->get($code) === null) {
                continue;
            }
            $countries[$code] = [
                'name' => class_exists(\Locale::class) ? \Locale::getDisplayRegion("-{$code}", $locale) : $code,
                'regions' => ($regions[$code] ?? collect())->mapWithKeys(fn ($region) => [$region->region_id => $region->name ?: $region->default_name])->all(),
            ];
        }
        $collator = class_exists(\Collator::class) ? new \Collator($locale) : null;
        uasort($countries, fn ($a, $b) => $collator ? $collator->compare($a['name'], $b['name']) : strcmp($a['name'], $b['name']));

        return $countries;
    }

    protected function isAllowed(string $country, int|string|null $store = null): bool
    {
        // without a setting all countries are allowed
        $allowed = Settings::make()->get('general/country/allow', null, $store);

        return ! $allowed || in_array($country, explode(',', $allowed), true);
    }
}
