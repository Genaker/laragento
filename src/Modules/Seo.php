<?php

namespace Laragento\Modules;

/**
 * What search engines read: titles and robots of Content > Design > Configuration, and the data of a page for them (https://schema.org).
 * The arrays of product(), breadcrumbs() and shop() are for <script type="application/ld+json">, json() makes a safe text of them.
 */
class Seo extends Module
{
    /** The title of a page as in Magento, with the prefix and the suffix of the shop; without a text it is the usual title of the shop */
    public static function title(?string $text = null, int|string|null $store = null): string
    {
        $settings = Settings::many(['design/head/default_title', 'design/head/title_prefix', 'design/head/title_suffix'], $store);
        $text = trim((string) $text) !== '' ? $text : $settings['design/head/default_title'];

        return trim(implode(' ', array_filter(array_map(fn ($part) => trim((string) $part), [
            $settings['design/head/title_prefix'], $text, $settings['design/head/title_suffix'],
        ]), fn ($part) => $part !== '')));
    }

    /** The usual description of a page that has no own one */
    public static function description(?string $text = null, int|string|null $store = null): string
    {
        $text = trim((string) $text) !== '' ? $text : Settings::get('design/head/default_description', '', $store);

        return static::plain((string) $text, 320);
    }

    /** INDEX,FOLLOW, or what is chosen for the whole shop: a test shop has NOINDEX,NOFOLLOW there */
    public static function robots(int|string|null $store = null): string
    {
        return (string) Settings::get('design/search_engine_robots/default_robots', 'INDEX,FOLLOW', $store);
    }

    /**
     * robots.txt: the text of the admin panel, or $rules when there is none
     *
     * @param string|null $sitemap the whole address of the sitemap
     */
    public static function robotsFile(string $rules, ?string $sitemap = null, int|string|null $store = null): string
    {
        $own = trim((string) Settings::get('design/search_engine_robots/custom_instructions', '', $store));

        return ($own !== '' ? $own : trim($rules))."\n".($sitemap ? "\nSitemap: {$sitemap}\n" : '');
    }

    /**
     * @param array $product Products::get(), with 'gallery' and 'configurations' it tells more
     * @param string $url the whole address of the page
     * @param string|null $currency code of the prices; without it they are in the currency of the shop
     * @param \Closure|null $picture fn (string $image): string makes a whole address of a picture
     */
    public static function product(array $product, string $url, ?string $currency = null, float $rate = 1, int|string|null $store = null, ?\Closure $picture = null): array
    {
        $prices = array_filter(array_column($product['configurations']['variants'] ?? [], 'price'), fn ($price) => $price !== null) ?: [$product['price'] ?? null];
        $money = fn ($price) => number_format(static::cents((float) $price * $rate), 2, '.', '');
        $offer = [
            'priceCurrency' => $currency ?? Currencies::base($store), 'url' => $url,
            'availability' => 'https://schema.org/'.($product['in_stock'] ? 'InStock' : 'OutOfStock'),
        ];
        $images = array_column(array_filter($product['gallery'] ?? [], fn ($one) => ! $one['video']), 'image') ?: array_filter([$product['image'] ?? null]);
        $text = static::plain((string) (($product['short_description'] ?? null) ?: ($product['description'] ?? null) ?: ($product['meta_description'] ?? '')), 5000);

        return array_filter([
            '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product['name'], 'sku' => $product['sku'], 'url' => $url,
            'image' => array_values(array_map($picture ?? fn ($image) => $image, $images)), 'description' => $text,
            'offers' => $prices === [null] ? null : (min($prices) < max($prices)
                ? ['@type' => 'AggregateOffer', 'lowPrice' => $money(min($prices)), 'highPrice' => $money(max($prices)), 'offerCount' => count($prices)]
                : ['@type' => 'Offer', 'price' => $money(min($prices))]) + $offer,
            'aggregateRating' => empty($product['reviews']) ? null : [
                '@type' => 'AggregateRating', 'ratingValue' => (string) round($product['rating'] / 20, 1), 'reviewCount' => $product['reviews'],
            ],
        ]);
    }

    /** @param array<string, string> $places the whole address => name, from the home page */
    public static function breadcrumbs(array $places): array
    {
        $items = [];
        foreach ($places as $url => $name) {
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => $name, 'item' => $url];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /** The shop itself, for the home page: Stores > Configuration > General > Store Information */
    public static function shop(string $url, int|string|null $store = null, ?string $logo = null): array
    {
        $about = fn (string $name) => Settings::get("general/store_information/{$name}", null, $store);
        $address = array_filter([
            'streetAddress' => implode(', ', array_filter([$about('street_line1'), $about('street_line2')])), 'addressLocality' => $about('city'),
            'postalCode' => $about('postcode'), 'addressCountry' => $about('country_id'),
        ]);

        return array_filter([
            '@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $about('name') ?: static::title(null, $store), 'url' => $url, 'logo' => $logo,
            'telephone' => $about('phone'), 'vatID' => $about('merchant_vat_number'), 'address' => isset($address['streetAddress']) || isset($address['addressLocality'])
                ? ['@type' => 'PostalAddress'] + $address : null,
        ]);
    }

    /** Ready for a page: a text of a product cannot close the script */
    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function plain(string $html, int $limit): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('~<(style|script)\b.*?</\1>|<(br|/p|/li|/div|/h\d)\b[^>]*>~is', ' ', $html)), ENT_QUOTES);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit - 1)).'…' : $text;
    }
}
