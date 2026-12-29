<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogCategoryEntity;
use Laragento\Models\CatalogProductEntity;

/**
 * Everything for sitemap.xml, with the settings of Stores > Configuration > Catalog > XML Sitemap. A big catalog is in parts:
 *
 * foreach (Sitemap::parts() as $part) { $urls = Sitemap::make()->urls($part); }   // pages, categories, products-1, products-2...
 */
class Sitemap extends Module
{
    private const SIZE = 5000;

    /** @return string[] names of the parts */
    public function parts(int|string|null $store = null): array
    {
        $products = $this->products($this->storeId($store))->count();

        return ['pages', 'categories', ...array_map(fn ($number) => "products-{$number}", $products ? range(1, (int) ceil($products / self::SIZE)) : [])];
    }

    /**
     * @return array|null of ['url' => without the first slash, 'changed' => 2026-12-28, 'often' => daily..., 'priority' => '0.5', 'images' => for
     *   products, of ['image', 'title']]; null when there is no such part
     */
    public function urls(string $part, int|string|null $store = null): ?array
    {
        $storeId = $this->storeId($store);

        return match (true) {
            $part === 'pages' => $this->ofPages($storeId),
            $part === 'categories' => $this->ofCategories($storeId),
            (bool) preg_match('/^products-([1-9]\d{0,4})$/', $part, $found) => (int) $found[1] <= count($this->parts($storeId)) - 2 ? $this->ofProducts($storeId, (int) $found[1]) : null,
            default => null,
        };
    }

    // inside

    protected function ofPages(int $storeId): array
    {
        $about = $this->about('page', $storeId);
        // the home page has the address of the shop, and the others are for the shop itself
        $special = Settings::make()->many(['web/default/cms_home_page', 'web/default/cms_no_route', 'web/default/cms_no_cookies'], $storeId);
        $rows = $this->table('cms_page as p')->join('cms_page_store as s', 's.page_id', '=', 'p.page_id')->where('p.is_active', 1)
            ->whereIn('s.store_id', [0, $storeId])->whereNotIn('p.identifier', array_map(
                fn ($page) => explode('|', (string) $page)[0], array_values($special + ['web/default/cms_no_cookies' => 'enable-cookies'])
            ))->where('p.identifier', '<>', 'enable-cookies')->orderBy('p.page_id')->get(['p.identifier', 'p.update_time']);
        $home = $this->about('store', $storeId);

        return [
            ['url' => '', 'changed' => null] + $home + ['images' => []],
            ...$rows->unique('identifier')->map(fn ($row) => ['url' => $row->identifier, 'changed' => $this->day($row->update_time)] + $about + ['images' => []])->values()->all(),
        ];
    }

    protected function ofCategories(int $storeId): array
    {
        $about = $this->about('category', $storeId);
        $root = $this->table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')->where('s.store_id', $storeId)->value('g.root_category_id');
        $rows = CatalogCategoryEntity::forStore($storeId)->select(['entity_id', 'updated_at'])->where('path', 'like', "1/{$root}/%")
            ->whereAttribute('is_active', 1)->orderBy('path')->get();
        $urls = Urls::make()->many('category', Catalog::make()->shownCategories($rows->pluck('entity_id')->map(fn ($id) => (int) $id)->all(), $storeId), $storeId);

        return $rows->filter(fn ($row) => isset($urls[$row->entity_id]))
            ->map(fn ($row) => ['url' => $urls[$row->entity_id], 'changed' => $this->day($row->updated_at)] + $about + ['images' => []])->values()->all();
    }

    protected function ofProducts(int $storeId, int $page): array
    {
        $about = $this->about('product', $storeId);
        $images = (string) Settings::make()->get('sitemap/product/image_include', 'all', $storeId);
        $rows = $this->products($storeId)->select(['entity_id', 'updated_at'])->selectAttributes(['name', 'image'])->orderBy('entity_id')->forPage($page, self::SIZE)->get();
        $ids = $rows->pluck('entity_id')->map(fn ($id) => (int) $id)->all();
        $urls = Urls::make()->many('product', Catalog::make()->shown($ids, $storeId), $storeId);
        $galleries = $images === 'all' && $ids ? Products::make()->parts($ids, ['gallery'], 0, $storeId)['gallery'] : [];

        return $rows->filter(fn ($row) => isset($urls[$row->entity_id]))->map(function ($row) use ($urls, $about, $images, $galleries, $storeId) {
            $files = $images === 'base' && $row->image && $row->image !== 'no_selection' ? [Products::make()->image($row->image, $storeId)]
                : array_column(array_filter($galleries[$row->entity_id] ?? [], fn ($one) => ! $one['video']), 'image');

            return ['url' => $urls[$row->entity_id], 'changed' => $this->day($row->updated_at)] + $about
                + ['images' => array_map(fn ($image) => ['image' => $image, 'title' => (string) $row->name], $files)];
        })->values()->all();
    }

    /** The products that have their own page */
    protected function products(int $storeId)
    {
        return CatalogProductEntity::forStore($storeId)->whereAttribute('status', 1)->whereAttributeIn('visibility', [2, 3, 4])
            ->whereIn('entity_id', $this->table('catalog_product_website')->select('product_id')->where('website_id', $this->websiteId($storeId)));
    }

    protected function about(string $type, int $storeId): array
    {
        $priority = ['page' => '0.25', 'category' => '0.5', 'product' => '1', 'store' => '1'][$type];

        return ['often' => Settings::make()->get("sitemap/{$type}/changefreq", 'daily', $storeId), 'priority' => Settings::make()->get("sitemap/{$type}/priority", $priority, $storeId)];
    }

    protected function day(mixed $time): ?string
    {
        return $time ? substr((string) $time, 0, 10) : null;
    }
}
