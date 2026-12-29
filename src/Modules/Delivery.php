<?php

namespace Laragento\Modules;

use Laragento\Events\DeliveryFound;

/** Flat Rate, Table Rates and Free Shipping of Stores > Configuration > Sales > Delivery Methods. Checkout uses it. */
class Delivery extends Module
{
    /**
     * @param array $cart 'lines' (of 'qty', 'row', 'weight', 'is_virtual', 'free'), 'subtotal', 'with_discount' and 'is_free'
     * @return array code => ['code', 'title', 'price']
     */
    public static function methods(array $cart, array $address, int $storeId): array
    {
        $lines = array_filter($cart['lines'], fn ($line) => ! $line['is_virtual']);
        $cart['qty'] = array_sum(array_column($lines, 'qty'));
        $methods = [];
        foreach (['flatrate' => 'flatRate', 'freeshipping' => 'freeShipping', 'tablerate' => 'tableRate'] as $carrier => $count) {
            $fields = ['active', 'title', 'name', 'sallowspecific', 'specificcountry', 'price', 'type', 'handling_fee', 'handling_type',
                'handling_action', 'free_shipping_subtotal', 'condition_name', 'include_virtual_price', 'sort_order', 'tax_including'];
            $values = Settings::many(array_map(fn ($field) => "carriers/{$carrier}/{$field}", $fields), $storeId);
            $settings = [];
            foreach ($fields as $field) {
                $settings[$field] = $values["carriers/{$carrier}/{$field}"];
            }
            if (! $settings['active'] || ($settings['sallowspecific']
                && ! in_array($address['country_id'] ?? '', explode(',', (string) $settings['specificcountry']), true))
            ) {
                continue;
            }
            $price = static::$count($settings, $lines, $cart, $address, $storeId);
            if ($price !== null) {
                $code = $carrier.'_'.['flatrate' => 'flatrate', 'freeshipping' => 'freeshipping', 'tablerate' => 'bestway'][$carrier];
                $methods[$code] = [
                    'code' => $code, 'title' => trim("{$settings['title']} - {$settings['name']}", ' -'), 'price' => static::cents($price),
                    'sort' => (int) $settings['sort_order'],
                ];
            }
        }
        uasort($methods, fn ($a, $b) => [$a['sort'], $a['price']] <=> [$b['sort'], $b['price']]);

        $methods = array_map(fn ($method) => array_diff_key($method, ['sort' => 1]), $methods);
        static::tell($found = new DeliveryFound($methods, $cart, $address, $storeId));

        return $found->methods;
    }

    private static function flatRate(array $settings, array $lines, array $cart): ?float
    {
        $free = 0;
        foreach ($lines as $line) {
            $free += $line['free'] ? $line['qty'] : 0;
        }
        if ($free == $cart['qty']) {
            return 0;
        }

        return match ($settings['type']) {
            'I' => static::withFee(($cart['qty'] - $free) * $settings['price'], $settings),
            'O' => static::withFee((float) $settings['price'], $settings),
            default => null,
        };
    }

    private static function freeShipping(array $settings, array $lines, array $cart): ?float
    {
        if ($settings['tax_including']) {
            throw new ModuleException('Free delivery from a sum with the tax can be counted only by Magento');
        }

        return $cart['is_free'] || $cart['with_discount'] >= (float) $settings['free_shipping_subtotal'] ? 0.0 : null;
    }

    private static function tableRate(array $settings, array $lines, array $cart, array $address, int $storeId): ?float
    {
        $condition = $settings['condition_name'] ?: 'package_weight';
        $virtual = $settings['include_virtual_price'] ? 0
            : array_sum(array_column(array_filter($cart['lines'], fn ($line) => $line['is_virtual']), 'row'));
        $freeQty = $freeRow = $weight = 0;
        foreach ($lines as $line) {
            $isFree = $line['free'] || $cart['is_free'];
            if ($isFree) {
                $freeQty += $line['qty'] - ($line['free'] === false ? 1 : (is_numeric($line['free']) ? $line['free'] : 0));
                $freeRow += $line['row'];
            }
            $freePieces = is_numeric($line['free']) ? (float) $line['free'] : 0;
            $weight += $cart['is_free'] || $line['free'] === true ? 0 : $line['weight'] * max(0, $line['qty'] - $freePieces);
        }
        $value = fn (float $subtotal, float $discounted, float $qty) => match ($condition) {
            'package_weight' => $weight,
            'package_value' => $subtotal,
            'package_value_with_discount' => $discounted,
            'package_qty' => $qty,
            default => throw new ModuleException("Table rates by \"{$condition}\" can be counted only by Magento"),
        };
        $price = static::rate($condition, $value($cart['subtotal'] - $virtual, $cart['with_discount'] - $virtual, $cart['qty'] - $freeQty), $address, $storeId);
        if ($price !== null) {
            return $freeQty == $cart['qty'] ? 0 : static::withFee($price, $settings);
        }

        return $freeQty == $cart['qty'] && static::rate($condition, $value($freeRow, $freeRow, $freeQty), $address, $storeId) !== null ? 0 : null;
    }

    private static function rate(string $condition, float $value, array $address, int $storeId): ?float
    {
        $region = (int) ($address['region_id'] ?? 0);
        $postcode = (string) ($address['postcode'] ?? '');
        $short = preg_match('/^(.+)-(.+)$/', $postcode, $parts) ? $parts[1] : $postcode;
        $price = static::table('shipping_tablerate')->where('website_id', static::websiteId($storeId))
            ->where('condition_name', $condition)->where('condition_value', '<=', round($value, 4))
            ->whereIn('dest_region_id', array_unique([0, $region]))
            ->where(fn ($place) => $place
                ->where(fn ($own) => $own->where('dest_country_id', $address['country_id'] ?? '')->whereIn('dest_zip', array_unique(['*', '', $postcode, $short])))
                ->orWhere(fn ($any) => $any->where('dest_country_id', '0')->where('dest_zip', '*')))
            ->orderByDesc('dest_country_id')->orderByDesc('dest_region_id')->orderByDesc('dest_zip')->orderByDesc('condition_value')
            ->value('price');

        return $price === null || $price < 0 ? null : (float) $price;
    }

    private static function withFee(float $price, array $settings): float
    {
        $fee = (float) $settings['handling_fee'];

        return $settings['handling_type'] === 'P' ? $price + $price * $fee / 100 : $price + $fee;
    }
}
