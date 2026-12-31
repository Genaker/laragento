<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Settings;
use Laragento\Modules\Stores;
use Laragento\Modules\Urls;

class StoreConfig implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return $this->of($context->store());
    }

    /** Field => [path of the setting, what Magento has when nothing is set] */
    private const SETTINGS = [
        'absolute_footer' => ['design/footer/absolute_footer', null],
        'allow_guests_to_write_product_reviews' => ['catalog/review/allow_guest', '1'],
        'allow_items' => ['sales/gift_options/allow_items', null],
        'allow_order' => ['sales/gift_options/allow_order', null],
        'autocomplete_on_storefront' => ['customer/password/autocomplete_on_storefront', '0'],
        'base_currency_code' => ['currency/options/base', 'USD'],
        'cart_expires_in_days' => ['checkout/cart/delete_quote_after', '30'],
        'cart_merge_preference' => ['checkout/cart/cart_merge_preference', 'merge'],
        'cart_summary_display_quantity' => ['checkout/cart_link/use_qty', '1'],
        'catalog_default_sort_by' => ['catalog/frontend/default_sort_by', 'position'],
        'category_url_suffix' => ['catalog/seo/category_url_suffix', '.html'],
        'check_money_order_enable_for_specific_countries' => ['payment/checkmo/allowspecific', '0'],
        'check_money_order_enabled' => ['payment/checkmo/active', '1'],
        'check_money_order_make_check_payable_to' => ['payment/checkmo/payable_to', null],
        'check_money_order_max_order_total' => ['payment/checkmo/max_order_total', null],
        'check_money_order_min_order_total' => ['payment/checkmo/min_order_total', null],
        'check_money_order_new_order_status' => ['payment/checkmo/order_status', 'pending'],
        'check_money_order_payment_from_specific_countries' => ['payment/checkmo/specificcountry', null],
        'check_money_order_send_check_to' => ['payment/checkmo/mailing_address', null],
        'check_money_order_sort_order' => ['payment/checkmo/sort_order', null],
        'check_money_order_title' => ['payment/checkmo/title', 'Check / Money order'],
        'cms_home_page' => ['web/default/cms_home_page', 'home'],
        'cms_no_cookies' => ['web/default/cms_no_cookies', 'enable-cookies'],
        'cms_no_route' => ['web/default/cms_no_route', 'no-route'],
        'configurable_product_image' => ['checkout/cart/configurable_product_image', 'PARENT'],
        'configurable_thumbnail_source' => ['checkout/cart/configurable_product_image', 'parent'],
        'contact_enabled' => ['contact/contact/enabled', '1'],
        'copyright' => ['design/footer/copyright', 'Copyright © 2013-present Magento, Inc. All rights reserved.'],
        'countries_with_required_region' => ['general/region/state_required', 'BR,CA,CH,EE,ES,LT,LV,RO,US,AL,AR,HR,IN,AU,BY,BE,BO,BG,CL,CN,CO,CR,CZ,DK,EC,GR,GY,IS,IT,MX,PY,PE,PL,PT,SR,SE,UA,UY,VE'],
        'create_account_confirmation' => ['customer/create_account/confirm', '0'],
        'customer_access_token_lifetime' => ['oauth/access_token_lifetime/customer', '1'],
        'default_country' => ['general/country/default', 'US'],
        'default_description' => ['design/head/default_description', null],
        'default_keywords' => ['design/head/default_keywords', null],
        'default_title' => ['design/head/default_title', null],
        'demonotice' => ['design/head/demonotice', '0'],
        'display_product_prices_in_catalog' => ['tax/display/type', '1'],
        'display_shipping_prices' => ['tax/display/shipping', '1'],
        'display_state_if_optional' => ['general/region/display_all', '1'],
        'fixed_product_taxes_apply_tax_to_fpt' => ['tax/weee/apply_vat', '0'],
        'fixed_product_taxes_display_prices_in_emails' => ['tax/weee/display_email', '1'],
        'fixed_product_taxes_display_prices_in_product_lists' => ['tax/weee/display_list', '1'],
        'fixed_product_taxes_display_prices_in_sales_modules' => ['tax/weee/display_sales', '1'],
        'fixed_product_taxes_display_prices_on_product_view_page' => ['tax/weee/display', '1'],
        'fixed_product_taxes_enable' => ['tax/weee/enable', '0'],
        'fixed_product_taxes_include_fpt_in_subtotal' => ['tax/weee/include_in_subtotal', '0'],
        'front' => ['web/default/front', 'cms'],
        'graphql_share_customer_group' => ['customer/account_information/graphql_share_customer_group', '1'],
        'grid_per_page' => ['catalog/frontend/grid_per_page', '12'],
        'grid_per_page_values' => ['catalog/frontend/grid_per_page_values', '12,24,36'],
        'grouped_product_image' => ['checkout/cart/grouped_product_image', 'ITSELF'],
        'head_includes' => ['design/head/includes', null],
        'head_shortcut_icon' => ['design/head/shortcut_icon', null],
        'header_logo_src' => ['design/header/logo_src', null],
        'is_checkout_agreements_enabled' => ['checkout/options/enable_agreements', '0'],
        'is_guest_checkout_enabled' => ['checkout/options/guest_checkout', '1'],
        'is_one_page_checkout_enabled' => ['checkout/options/onepage_checkout_enabled', '1'],
        'list_mode' => ['catalog/frontend/list_mode', 'grid-list'],
        'list_per_page' => ['catalog/frontend/list_per_page', '10'],
        'list_per_page_values' => ['catalog/frontend/list_per_page_values', '5,10,15,20,25'],
        'logo_alt' => ['design/header/logo_alt', null],
        'logo_height' => ['design/header/logo_height', null],
        'logo_width' => ['design/header/logo_width', null],
        'magento_wishlist_general_is_enabled' => ['wishlist/general/active', '1'],
        'max_items_in_order_summary' => ['checkout/options/max_items_display_count', '10'],
        'minicart_display' => ['checkout/sidebar/display', '1'],
        'minicart_max_items' => ['checkout/sidebar/max_items_display_count', '10'],
        'minimum_password_length' => ['customer/password/minimum_password_length', '8'],
        'newsletter_enabled' => ['newsletter/general/active', '1'],
        'no_route' => ['web/default/no_route', 'cms/noroute/index'],
        'optional_zip_countries' => ['general/country/optional_zip_countries', 'HK,IE,MO,PA,GB'],
        'order_cancellation_enabled' => ['sales/cancellation/enabled', '0'],
        'orders_invoices_credit_memos_display_full_summary' => ['tax/sales_display/full_summary', '0'],
        'orders_invoices_credit_memos_display_grandtotal' => ['tax/sales_display/grandtotal', '0'],
        'orders_invoices_credit_memos_display_price' => ['tax/sales_display/price', '1'],
        'orders_invoices_credit_memos_display_shipping_amount' => ['tax/sales_display/shipping', '1'],
        'orders_invoices_credit_memos_display_subtotal' => ['tax/sales_display/subtotal', '1'],
        'orders_invoices_credit_memos_display_zero_tax' => ['tax/sales_display/zero_tax', '0'],
        'payment_payflowpro_cc_vault_active' => ['payment/payflowpro_cc_vault/active', null],
        'product_reviews_enabled' => ['catalog/review/active', '1'],
        'product_url_suffix' => ['catalog/seo/product_url_suffix', '.html'],
        'required_character_classes_number' => ['customer/password/required_character_classes_number', '3'],
        'share_applied_cart_rule' => ['promo/graphql/share_applied_cart_rule', '1'],
        'shopping_cart_display_full_summary' => ['tax/cart_display/full_summary', '0'],
        'shopping_cart_display_grand_total' => ['tax/cart_display/grandtotal', '0'],
        'shopping_cart_display_price' => ['tax/cart_display/price', '1'],
        'shopping_cart_display_shipping' => ['tax/cart_display/shipping', '1'],
        'shopping_cart_display_subtotal' => ['tax/cart_display/subtotal', '1'],
        'shopping_cart_display_tax_gift_wrapping' => ['tax/cart_display/gift_wrapping', null],
        'shopping_cart_display_zero_tax' => ['tax/cart_display/zero_tax', '0'],
        'show_cms_breadcrumbs' => ['web/default/show_cms_breadcrumbs', '1'],
        'timezone' => ['general/locale/timezone', 'America/Los_Angeles'],
        'title_prefix' => ['design/head/title_prefix', null],
        'title_separator' => ['catalog/seo/title_separator', '-'],
        'title_suffix' => ['design/head/title_suffix', null],
        'use_store_in_url' => ['web/url/use_store', '0'],
        'weight_unit' => ['general/locale/weight_unit', 'lbs'],
        'welcome' => ['design/header/welcome', 'Default welcome msg!'],
        'zero_subtotal_enable_for_specific_countries' => ['payment/free/allowspecific', '0'],
        'zero_subtotal_enabled' => ['payment/free/active', '1'],
        'zero_subtotal_new_order_status' => ['payment/free/order_status', 'pending'],
        'zero_subtotal_payment_action' => ['payment/free/payment_action', 'authorize_capture'],
        'zero_subtotal_payment_from_specific_countries' => ['payment/free/specificcountry', null],
        'zero_subtotal_sort_order' => ['payment/free/sort_order', '1'],
        'zero_subtotal_title' => ['payment/free/title', 'No Payment Information Required'],
    ];

    /** Yes or no: a setting is a text, and "0" must be false */
    private const FLAGS = [
        'autocomplete_on_storefront', 'check_money_order_enable_for_specific_countries', 'check_money_order_enabled', 'contact_enabled',
        'create_account_confirmation', 'display_state_if_optional', 'fixed_product_taxes_apply_tax_to_fpt', 'fixed_product_taxes_enable',
        'fixed_product_taxes_include_fpt_in_subtotal', 'graphql_share_customer_group', 'is_checkout_agreements_enabled', 'is_guest_checkout_enabled',
        'is_one_page_checkout_enabled', 'minicart_display', 'newsletter_enabled', 'order_cancellation_enabled',
        'orders_invoices_credit_memos_display_full_summary', 'orders_invoices_credit_memos_display_grandtotal',
        'orders_invoices_credit_memos_display_zero_tax', 'share_applied_cart_rule', 'shopping_cart_display_full_summary',
        'shopping_cart_display_grand_total', 'shopping_cart_display_zero_tax', 'use_store_in_url', 'zero_subtotal_enable_for_specific_countries',
        'zero_subtotal_enabled',
    ];

    public function of(int $store): array
    {
        $place = Finder::make()->place($store);
        $settings = Settings::make()->many([...array_column(self::SETTINGS, 0), ...self::OWN], $store);
        $view = Stores::make()->views()[$place->code];
        // a shop that has not set it has one address for everything
        $settings['web/secure/base_url'] = ($settings['web/secure/base_url'] ?? '') ?: '{{unsecure_base_url}}';
        $url = fn (string $path) => str_replace(['{{secure_base_url}}', '{{unsecure_base_url}}', '{{base_url}}'],
            [$settings['web/secure/base_url'], $settings['web/unsecure/base_url'] ?? '/', '/'], (string) $settings[$path]);
        $answer = [
            'id' => $store, 'code' => $place->code, 'store_code' => $place->code, 'store_name' => $place->name, 'store_sort_order' => $place->sort_order,
            'is_default_store' => (int) $place->default_store_id === $store, 'store_group_code' => $place->group_code, 'store_group_name' => $place->group_name,
            'is_default_store_group' => (int) $place->default_group_id === (int) $place->group_id, 'website_id' => $place->website_id,
            'website_code' => $place->website_code, 'website_name' => $place->website_name, 'locale' => $view['locale'], 'default_display_currency_code' => $view['currency'],
            'root_category_id' => $place->root_category_id, 'root_category_uid' => Uid::of($place->root_category_id),
            'base_url' => $url('web/unsecure/base_url'), 'secure_base_url' => $url('web/secure/base_url'),
            'base_link_url' => $url('web/unsecure/base_link_url') ?: $url('web/unsecure/base_url'), 'secure_base_link_url' => $url('web/secure/base_link_url') ?: $url('web/secure/base_url'),
            'base_media_url' => $url('web/unsecure/base_media_url') ?: rtrim($url('web/unsecure/base_url'), '/').'/media/', 'secure_base_media_url' => Urls::make()->media('', $store),
            'base_static_url' => $url('web/unsecure/base_static_url') ?: rtrim($url('web/unsecure/base_url'), '/').'/static/',
            'secure_base_static_url' => $url('web/secure/base_static_url') ?: rtrim($url('web/secure/base_url'), '/').'/static/',
        ];
        foreach (self::SETTINGS as $field => [$path, $default]) {
            $value = $settings[$path] ?? $default;
            $answer[$field] = in_array($field, self::FLAGS, true) ? ! in_array($value, [null, '', '0', 'false'], true) : ($value === '' ? null : $value);
        }
        foreach (['configurable_product_image', 'grouped_product_image'] as $field) {
            $answer[$field] = strtoupper($answer[$field]);
        }

        return $answer;
    }

    private const OWN = [
        'web/unsecure/base_url', 'web/secure/base_url', 'web/unsecure/base_link_url', 'web/secure/base_link_url', 'web/unsecure/base_media_url', 'web/unsecure/base_static_url', 'web/secure/base_static_url',
    ];
}
