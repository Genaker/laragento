<?php

namespace Laragento\Modules;

use Carbon\CarbonImmutable;

/**
 * Settings of the shop, as in Stores > Configuration: Settings::make()->get('general/locale/timezone')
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
        'cataloginventory/options/can_back_in_stock' => '1',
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
        'tax/calculation/discount_tax' => '0',
        'tax/classes/shipping_tax_class' => '0',
        'tax/classes/default_customer_tax_class' => '3',
        'shipping/origin/country_id' => 'US',
        'shipping/origin/region_id' => '12',
        'shipping/origin/postcode' => '90034',
        'sales/minimum_order/include_discount_amount' => '1',
        'sales/minimum_order/tax_including' => '1',
        'catalog/review/active' => '1',
        'catalog/review/allow_guest' => '1',
        'newsletter/general/active' => '1',
        'newsletter/subscription/allow_guest_subscribe' => '1',
        'newsletter/subscription/confirm' => '0',
        'sales_email/general/async_sending' => '0',
        'sales_email/order/enabled' => '1',
        'sales_email/order/template' => 'sales_email_order_template',
        'sales_email/order/guest_template' => 'sales_email_order_guest_template',
        'sales_email/order/identity' => 'sales',
        'sales_email/order/copy_method' => 'bcc',
        'sales_email/invoice/enabled' => '1',
        'sales_email/invoice/template' => 'sales_email_invoice_template',
        'sales_email/invoice/guest_template' => 'sales_email_invoice_guest_template',
        'sales_email/invoice/identity' => 'sales',
        'sales_email/invoice/copy_method' => 'bcc',
        'sales_email/shipment/enabled' => '1',
        'sales_email/shipment/template' => 'sales_email_shipment_template',
        'sales_email/shipment/guest_template' => 'sales_email_shipment_guest_template',
        'sales_email/shipment/identity' => 'sales',
        'sales_email/shipment/copy_method' => 'bcc',
        'sales_email/creditmemo/enabled' => '1',
        'sales_email/creditmemo/template' => 'sales_email_creditmemo_template',
        'sales_email/creditmemo/guest_template' => 'sales_email_creditmemo_guest_template',
        'sales_email/creditmemo/identity' => 'sales',
        'sales_email/creditmemo/copy_method' => 'bcc',
        'contact/contact/enabled' => '1',
        'admin/security/use_case_sensitive_login' => '0',
        'admin/security/session_lifetime' => '900',
        'admin/security/lockout_failures' => '6',
        'admin/security/lockout_threshold' => '30',
        'admin/security/password_lifetime' => '90',
        'admin/security/password_is_forced' => '1',
        'contact/email/recipient_email' => 'hello@example.com',
        'contact/email/sender_email_identity' => 'custom2',
        'contact/email/email_template' => 'contact_email_email_template',
        'checkout/options/enable_agreements' => '0',
        'catalog/productalert/allow_price' => '0',
        'catalog/productalert/allow_stock' => '0',
        'webapi/jwtauth/jwt_alg' => 'HS256',
        'webapi/jwtauth/customer_expiration' => '60',
        'general/locale/timezone' => 'America/Los_Angeles',
        'web/default/cms_home_page' => 'home',
        'web/default/cms_no_route' => 'no-route',
        'trans_email/ident_general/name' => 'Owner',
        'trans_email/ident_general/email' => 'owner@example.com',
        'trans_email/ident_sales/name' => 'Sales',
        'trans_email/ident_sales/email' => 'sales@example.com',
        'trans_email/ident_support/name' => 'CustomerSupport',
        'trans_email/ident_support/email' => 'support@example.com',
        'trans_email/ident_custom1/name' => 'Custom 1',
        'trans_email/ident_custom1/email' => 'custom1@example.com',
        'trans_email/ident_custom2/name' => 'Custom 2',
        'trans_email/ident_custom2/email' => 'custom2@example.com',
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
    public function get(string $path, mixed $default = null, int|string|null $store = null): mixed
    {
        return $this->many([$path], $store)[$path] ?? $default;
    }

    /**
     * Several settings with one query
     *
     * @return array path => value, null when nothing is known about it
     */
    public function many(array $paths, int|string|null $store = null): array
    {
        $scopes = ['default' => 0];
        if ($store !== null) {
            $storeId = $this->storeId($store);
            // the more exact scope comes later and wins
            $scopes += ['websites' => $this->websiteId($storeId), 'stores' => $storeId];
        }
        $values = array_intersect_key(self::DEFAULTS, array_flip($paths));
        $rows = Cache::make()->isOn(Cache::CONFIG) || Cache::make()->inBatch() ? $this->all() : $this->rows($paths);
        foreach ($scopes as $scope => $id) {
            $values = array_intersect_key($rows["{$scope} {$id}"] ?? [], array_flip($paths)) + $values;
        }

        return $values + array_fill_keys($paths, null);
    }

    /** Everything that is set in the shop; one short query tells if something has changed since the last time */
    protected function all(): array
    {
        return Cache::make()->remember(Cache::CONFIG, 'settings', fn () => $this->rows(), ['config'], fn () => $this->version());
    }

    /** It is another one after every change of the settings */
    public function version(): string
    {
        return Cache::make()->once('settings.version', function () {
            $last = $this->table('core_config_data')
                ->selectRaw('count(*) as number, max(config_id) as id, max(updated_at) as changed, localtimestamp as now')->first();
            // the time has only seconds: during a change and just after it nothing that is kept can be trusted
            $isNew = $last->changed !== null && strtotime($last->now) - strtotime($last->changed) < 3;

            return "{$last->number} {$last->id} {$last->changed}".($isNew ? ' ~'.microtime(true) : '');
        });
    }

    /** Not when they were changed just now: then version() is another one each time */
    public function isSettled(): bool
    {
        return ! str_contains($this->version(), '~');
    }

    /** @return array<string, array<string, ?string>> "stores 1" => [path => value] */
    protected function rows(?array $paths = null): array
    {
        $rows = [];
        foreach ($this->table('core_config_data')->when($paths !== null, fn ($some) => $some->whereIn('path', $paths))
            ->get(['path', 'scope', 'scope_id', 'value']) as $row) {
            $rows["{$row->scope} {$row->scope_id}"][$row->path] = $row->value;
        }

        return $rows;
    }

    /** For yes/no settings */
    public function isOn(string $path, int|string|null $store = null): bool
    {
        return ! in_array($this->get($path, null, $store), [null, '', '0', 'false'], true);
    }

    /** The time in the shop now; Magento keeps UTC in the database */
    public function now(int|string|null $store = null): CarbonImmutable
    {
        return CarbonImmutable::now($this->get('general/locale/timezone', null, $store));
    }
}
