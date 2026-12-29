<?php

namespace Laragento\Modules;

/**
 * Stores > Currency. All prices of the modules are in the base currency of the shop; for a visitor who has chosen another one:
 *
 * Currencies::format(Currencies::convert(52.0, 'EUR'), 'EUR', 'de_DE'); // 36,75 €
 */
class Currencies extends Module
{
    /** The currency of the prices in the catalog */
    public static function base(int|string|null $store = null): string
    {
        return (string) Settings::get('currency/options/base', 'USD', $store);
    }

    /** @return array<string, float> code => rate, the ones that are allowed in the admin panel and have a rate */
    public static function allowed(int|string|null $store = null): array
    {
        $storeId = static::storeId($store);
        $base = static::base($storeId);
        $codes = explode(',', (string) Settings::get('currency/options/allow', $base, $storeId));
        $rates = Cache::remember(Cache::CONFIG, "rates.{$base}", fn () => static::table('directory_currency_rate')->where('currency_from', $base)
            ->pluck('rate', 'currency_to')->all(), ['currencies']);
        $rates[$base] = 1;
        $allowed = [];
        foreach ($codes as $code) {
            if (($rates[$code] ?? 0) > 0) {
                $allowed[$code] = (float) $rates[$code];
            }
        }

        return $allowed + [$base => 1.0];
    }

    public static function rate(string $code, int|string|null $store = null): float
    {
        return static::allowed($store)[$code] ?? throw new ModuleException("The currency {$code} is not for this store");
    }

    /** From the base currency, rounded as a price */
    public static function convert(float $price, string $code, int|string|null $store = null): float
    {
        return static::cents($price * static::rate($code, $store));
    }

    /** With the sign and in the form of the language; the PHP extension "intl" is needed for that */
    public static function format(float $price, string $code, string $locale = 'en_US'): string
    {
        return class_exists(\NumberFormatter::class)
            ? (new \NumberFormatter($locale, \NumberFormatter::CURRENCY))->formatCurrency($price, $code)
            : number_format($price, 2).' '.$code;
    }
}
