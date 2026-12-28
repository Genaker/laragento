<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;

/** Addresses of products, categories and pages: Urls::find('joust-duffle-bag.html') */
class Urls extends Module
{
    private const TYPES = ['product', 'category', 'cms-page'];

    /**
     * What is at this address
     *
     * @return array{type: string, id: int, category: ?int, redirect: ?string, code: int}|null type is product, category,
     *   cms-page or custom. When redirect is not null, send the visitor there with this code (301 or 302).
     */
    public static function find(string $path, int|string|null $store = null): ?array
    {
        $path = trim((string) parse_url('/'.ltrim($path, '/'), PHP_URL_PATH), '/');
        // Magento finds the address with and without the last slash, and the exact one is better
        $row = static::table('url_rewrite')->where('store_id', static::storeId($store))
            ->whereIn('request_path', [$path, $path.'/'])
            ->get()->sortBy(fn ($row) => $row->request_path === $path ? 0 : 1)->first();
        if ($path === '' || $row === null) {
            return null;
        }
        $metadata = json_decode((string) $row->metadata, true);

        return [
            'type' => $row->entity_type,
            'id' => (int) $row->entity_id,
            'category' => isset($metadata['category_id']) ? (int) $metadata['category_id'] : null,
            'redirect' => $row->redirect_type ? $row->target_path : null,
            'code' => (int) $row->redirect_type ?: 200,
        ];
    }

    /** Address of a product, without the ones that go through a category */
    public static function product(int|string|CatalogProductEntity $product, int|string|null $store = null): ?string
    {
        $id = static::productId($product);

        return static::many('product', [$id], $store)[$id] ?? null;
    }

    public static function category(int $id, int|string|null $store = null): ?string
    {
        return static::many('category', [$id], $store)[$id] ?? null;
    }

    public static function page(int $id, int|string|null $store = null): ?string
    {
        return static::many('cms-page', [$id], $store)[$id] ?? null;
    }

    /** Address of a picture: Urls::media('catalog/product/m/b/mb01.jpg') */
    public static function media(string $path, int|string|null $store = null): string
    {
        $settings = Settings::many(['web/secure/base_media_url', 'web/secure/base_url'], $store);
        $base = $settings['web/secure/base_url'];
        // {{base_url}} is "the address that the visitor has opened"
        $base = $base === null || str_contains($base, '{{') ? '/' : rtrim($base, '/').'/';
        $media = str_replace('{{secure_base_url}}', $base, $settings['web/secure/base_media_url'] ?: '{{secure_base_url}}media/');

        return rtrim($media, '/').'/'.ltrim($path, '/');
    }

    /**
     * Many addresses with one query
     *
     * @param string $type product, category or cms-page
     * @param int[] $ids
     * @return array<int, string> ID => address
     */
    public static function many(string $type, array $ids, int|string|null $store = null): array
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new ModuleException('The type of an address is '.implode(', ', self::TYPES));
        }

        return static::load($type, $ids, static::storeId($store));
    }

    /** The same; in a batch it is for reading several lists at once, before they are asked for */
    public static function load(string $type, array $ids, int $storeId): array
    {
        return Cache::each("urls.{$type}.{$storeId}", $ids, fn ($missing) => static::table('url_rewrite')->where('store_id', $storeId)
            ->where('entity_type', $type)->whereIntegerInRaw('entity_id', $missing)->where('redirect_type', 0)
            ->whereNull('metadata')->orderByDesc('url_rewrite_id')
            ->pluck('request_path', 'entity_id')->all(), isLive: true);
    }
}
