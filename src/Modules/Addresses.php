<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/** The address book of a customer, and the countries and regions for the forms */
class Addresses extends Module
{
    private const FIELDS = ['firstname', 'lastname', 'company', 'street', 'city', 'region_id', 'region', 'postcode', 'country_id', 'telephone'];

    /** @return array of the fields with 'id', 'is_billing' and 'is_shipping' for the default ones */
    public static function list(CustomerEntity $customer): array
    {
        return static::table('customer_address_entity')->where('parent_id', $customer->entity_id)->where('is_active', 1)
            ->orderBy('entity_id')->get()->map(fn ($row) => ['id' => (int) $row->entity_id]
                + array_intersect_key((array) $row, array_flip(self::FIELDS)) + [
                    'is_billing' => (int) $row->entity_id === (int) $customer->default_billing,
                    'is_shipping' => (int) $row->entity_id === (int) $customer->default_shipping,
                ])->all();
    }

    /** @param int|null $id of an address of this customer to change; the first address of a customer is the default one */
    public static function save(CustomerEntity $customer, array $address, ?int $id = null, bool $isDefault = false): int
    {
        $fields = static::check($address);
        if ($id !== null && ! static::table('customer_address_entity')->where('entity_id', $id)->where('parent_id', $customer->entity_id)->exists()) {
            throw new ModuleException('There is no such address');
        }
        $id = static::db()->transaction(function () use ($customer, $fields, $id, $isDefault) {
            $fields['updated_at'] = gmdate('Y-m-d H:i:s');
            if ($id !== null) {
                static::table('customer_address_entity')->where('entity_id', $id)->update($fields);
            } else {
                $id = (int) static::table('customer_address_entity')->insertGetId(
                    $fields + ['parent_id' => $customer->entity_id, 'is_active' => 1, 'created_at' => $fields['updated_at']], 'entity_id'
                );
            }
            foreach (['default_billing', 'default_shipping'] as $default) {
                if ($isDefault || ! $customer->$default) {
                    static::table('customer_entity')->where('entity_id', $customer->entity_id)->update([$default => $id]);
                }
            }

            return $id;
        });
        $customer->refresh();

        return $id;
    }

    public static function delete(CustomerEntity $customer, int $id): void
    {
        static::table('customer_address_entity')->where('entity_id', $id)->where('parent_id', $customer->entity_id)->delete();
        foreach (['default_billing', 'default_shipping'] as $default) {
            static::table('customer_entity')->where('entity_id', $customer->entity_id)->where($default, $id)->update([$default => null]);
        }
        $customer->refresh();
    }

    /**
     * The same rules as in the forms of Magento; the region can be its ID, its code ("CA") or its name
     *
     * @return array the fields for a table of addresses
     */
    public static function check(array $address): array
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
        if (! static::table('directory_country')->where('country_id', $country)->exists() || ! static::isAllowed($country)) {
            throw new ModuleException('The shop does not deliver to this country');
        }
        if ($fields['postcode'] === null && ! in_array($country, explode(',', (string) Settings::get('general/country/optional_zip_countries')), true)) {
            throw new ModuleException('The address needs a postcode');
        }
        $wanted = $fields['region_id'] ?? $fields['region'];
        $region = $wanted === null ? null : static::table('directory_country_region')->where('country_id', $country)
            ->where(fn ($one) => $one->when(ctype_digit($wanted), fn ($id) => $id->where('region_id', $wanted),
                fn ($text) => $text->where('code', strtoupper($wanted))->orWhere('default_name', $wanted)))->first(['region_id', 'default_name']);
        if ($region === null && in_array($country, explode(',', (string) Settings::get('general/region/state_required')), true)
            && static::table('directory_country_region')->where('country_id', $country)->exists()
        ) {
            throw new ModuleException('Choose a state or a region');
        }
        $fields['region_id'] = $region?->region_id;
        $fields['region'] = $region->default_name ?? $fields['region'];

        return $fields;
    }

    /** @return array code => ['name', 'regions' => [ID => name]] */
    public static function countries(): array
    {
        $regions = static::table('directory_country_region')->orderBy('default_name')->get()->groupBy('country_id');
        $countries = [];
        foreach (static::table('directory_country')->pluck('country_id') as $code) {
            if (static::isAllowed($code)) {
                $countries[$code] = [
                    'name' => class_exists(\Locale::class) ? \Locale::getDisplayRegion("-{$code}", 'en') : $code,
                    'regions' => ($regions[$code] ?? collect())->pluck('default_name', 'region_id')->all(),
                ];
            }
        }
        uasort($countries, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $countries;
    }

    private static function isAllowed(string $country): bool
    {
        // without a setting all countries are allowed
        $allowed = Settings::get('general/country/allow');

        return ! $allowed || in_array($country, explode(',', $allowed), true);
    }
}
