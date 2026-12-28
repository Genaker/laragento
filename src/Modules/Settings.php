<?php

namespace Laragento\Modules;

use Carbon\CarbonImmutable;

/**
 * Settings of the shop, as in Stores > Configuration: Settings::get('general/locale/timezone')
 *
 * The value of the store is first, then of its website, then of the whole shop. A setting that nobody has changed is not in
 * the database but in the files of Magento; the ones that the modules need are here, for others give your own default value.
 * What is set in app/etc/env.php or app/etc/config.php is not seen.
 */
class Settings extends Module
{
    private const DEFAULTS = [
        'carriers/flatrate/active' => '1',
        'carriers/flatrate/title' => 'Flat Rate',
        'carriers/flatrate/name' => 'Fixed',
        'carriers/flatrate/price' => '5.00',
        'carriers/flatrate/type' => 'I',
        'carriers/flatrate/handling_type' => 'F',
        'carriers/tablerate/active' => '0',
        'carriers/tablerate/title' => 'Best Way',
        'carriers/tablerate/name' => 'Table Rate',
        'carriers/tablerate/condition_name' => 'package_weight',
        'carriers/tablerate/include_virtual_price' => '1',
        'carriers/tablerate/handling_type' => 'F',
        'carriers/freeshipping/active' => '0',
        'carriers/freeshipping/title' => 'Free Shipping',
        'carriers/freeshipping/name' => 'Free',
        'cataloginventory/options/can_subtract' => '1',
        'checkout/options/guest_checkout' => '1',
        'general/country/default' => 'US',
        'general/country/optional_zip_countries' => 'HK,IE,MO,PA,GB',
        'general/region/state_required' => 'AL,AR,BO,BR,BG,CA,CL,CN,CO,HR,DK,EC,EE,GR,GY,IS,IN,IT,LV,LT,MX,PY,PE,PL,PT,RO,ES,SR,SE,CH,UA,US,UY,VE',
        'payment/checkmo/active' => '1',
        'payment/checkmo/title' => 'Check / Money order',
        'payment/checkmo/order_status' => 'pending',
        'payment/banktransfer/active' => '0',
        'payment/banktransfer/title' => 'Bank Transfer Payment',
        'payment/banktransfer/order_status' => 'pending',
        'tax/calculation/algorithm' => 'TOTAL_BASE_CALCULATION',
        'tax/calculation/apply_after_discount' => '1',
        'tax/calculation/based_on' => 'shipping',
        'tax/calculation/price_includes_tax' => '0',
        'tax/calculation/shipping_includes_tax' => '0',
        'tax/classes/shipping_tax_class' => '0',
        'catalog/search/engine' => '',
        'catalog/search/postgres_index_prefix' => 'magento2',
        'catalog/review/active' => '1',
        'catalog/review/allow_guest' => '1',
        'newsletter/general/active' => '1',
        'newsletter/subscription/allow_guest_subscribe' => '1',
        'newsletter/subscription/confirm' => '0',
        'webapi/jwtauth/jwt_alg' => 'HS256',
        'webapi/jwtauth/customer_expiration' => '60',
        'general/locale/timezone' => 'America/Los_Angeles',
        'web/default/cms_home_page' => 'home',
        'currency/options/base' => 'USD',
        'currency/options/default' => 'USD',
        'currency/options/allow' => 'USD,EUR',
        'general/locale/code' => 'en_US',
        'cataloginventory/options/show_out_of_stock' => '0',
        'cataloginventory/item_options/manage_stock' => '1',
        'cataloginventory/item_options/backorders' => '0',
        'cataloginventory/item_options/min_qty' => '0',
        'cataloginventory/item_options/min_sale_qty' => '1',
        'cataloginventory/item_options/max_sale_qty' => '10000',
        'cataloginventory/item_options/notify_stock_qty' => '1',
        'cataloginventory/item_options/enable_qty_increments' => '0',
        'cataloginventory/item_options/qty_increments' => '1',
        'customer/account_share/scope' => '1',
        'customer/create_account/default_group' => '1',
        'customer/create_account/confirm' => '0',
        'customer/password/lockout_failures' => '10',
        'customer/password/lockout_threshold' => '10',
        'customer/password/minimum_password_length' => '8',
        'customer/password/required_character_classes_number' => '3',
    ];

    /** @param int|string|null $store ID or code; without it the value for the whole shop */
    public static function get(string $path, mixed $default = null, int|string|null $store = null): mixed
    {
        return static::many([$path], $store)[$path] ?? $default;
    }

    /**
     * Several settings with one query
     *
     * @return array path => value, null when nothing is known about it
     */
    public static function many(array $paths, int|string|null $store = null): array
    {
        $scopes = ['default' => 0];
        if ($store !== null) {
            $storeId = static::storeId($store);
            // the more exact scope comes later and wins
            $scopes += ['websites' => static::websiteId($storeId), 'stores' => $storeId];
        }
        $rows = static::table('core_config_data')->whereIn('path', $paths)
            ->where(function ($query) use ($scopes) {
                foreach ($scopes as $scope => $id) {
                    $query->orWhere(fn ($one) => $one->where('scope', $scope)->where('scope_id', $id));
                }
            })
            ->get(['path', 'scope', 'value'])->groupBy('scope');
        $values = array_intersect_key(self::DEFAULTS, array_flip($paths));
        foreach (array_keys($scopes) as $scope) {
            foreach ($rows[$scope] ?? [] as $row) {
                $values[$row->path] = $row->value;
            }
        }

        return $values + array_fill_keys($paths, null);
    }

    /** For yes/no settings */
    public static function isOn(string $path, int|string|null $store = null): bool
    {
        return ! in_array(static::get($path, null, $store), [null, '', '0', 'false'], true);
    }

    /** The time in the shop now; Magento keeps UTC in the database */
    public static function now(int|string|null $store = null): CarbonImmutable
    {
        return CarbonImmutable::now(static::get('general/locale/timezone', null, $store));
    }
}
