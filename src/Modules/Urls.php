<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;

/** Addresses of products, categories and pages: Urls::make()->find('joust-duffle-bag.html') */
class Urls extends Module
{
    private const TYPES = ['product', 'category', 'cms-page'];

    /**
     * What is at this address
     *
     * @return array{type: string, id: int, category: ?int, redirect: ?string, code: int}|null type is product, category,
     *                                                                                         cms-page or custom. When redirect is not null, send the visitor there with this code (301 or 302).
     */
    public function find(string $path, int|string|null $store = null): ?array
    {
        // not parse_url(): on some systems it spoils letters that are not Latin
        $path = trim(preg_replace('/[?#].*/s', '', $path), '/');
        // Magento finds the address with and without the last slash, and the exact one is better
        $row = $this->table('url_rewrite')->where('store_id', $this->storeId($store))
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
    public function product(int|string|CatalogProductEntity $product, int|string|null $store = null): ?string
    {
        $id = $this->productId($product);

        return $this->many('product', [$id], $store)[$id] ?? null;
    }

    public function category(int $id, int|string|null $store = null): ?string
    {
        return $this->many('category', [$id], $store)[$id] ?? null;
    }

    public function page(int $id, int|string|null $store = null): ?string
    {
        return $this->many('cms-page', [$id], $store)[$id] ?? null;
    }

    /** Address of a picture: Urls::make()->media('catalog/product/m/b/mb01.jpg') */
    public function media(string $path, int|string|null $store = null): string
    {
        $settings = Settings::make()->many(['web/secure/base_media_url', 'web/secure/base_url', 'web/unsecure/base_url'], $store);
        // a shop that has not set the secure address has one for everything
        $base = str_replace('{{unsecure_base_url}}', (string) $settings['web/unsecure/base_url'], $settings['web/secure/base_url'] ?: '{{unsecure_base_url}}') ?: null;
        // {{base_url}} is "the address that the visitor has opened"
        $base = $base === null || str_contains($base, '{{') ? '/' : rtrim($base, '/').'/';
        $media = str_replace('{{secure_base_url}}', $base, $settings['web/secure/base_media_url'] ?: '{{secure_base_url}}media/');

        return rtrim($media, '/').'/'.ltrim($path, '/');
    }

    /**
     * Many addresses with one query
     *
     * @param  string  $type  product, category or cms-page
     * @param  int[]  $ids
     * @return array<int, string> ID => address
     */
    public function many(string $type, array $ids, int|string|null $store = null): array
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new ModuleException('The type of an address is '.implode(', ', self::TYPES));
        }

        return $this->load($type, $ids, $this->storeId($store));
    }

    /** The same; in a batch it is for reading several lists at once, before they are asked for */
    public function load(string $type, array $ids, int $storeId): array
    {
        return Cache::make()->each("urls.{$type}.{$storeId}", $ids, fn ($missing) => $this->table('url_rewrite')->where('store_id', $storeId)
            ->where('entity_type', $type)->whereIntegerInRaw('entity_id', $missing)->where('redirect_type', 0)
            ->whereNull('metadata')->orderByDesc('url_rewrite_id')
            ->pluck('request_path', 'entity_id')->all(), isLive: true);
    }
}
