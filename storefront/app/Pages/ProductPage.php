<?php

namespace App\Pages;

use App\Choices;
use App\Head;
use App\Pictures;
use App\Shop;
use App\Widgets;
use Illuminate\Contracts\View\View;
use Laragento\Modules\Categories;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Seo;

class ProductPage
{
    private const PARTS = ['gallery', 'configurations', 'swatches', 'attributes', 'options', 'grouped', 'related', 'upsell'];

    public function __construct(private Shop $shop, private Widgets $widgets, private Head $head, private Choices $choices) {}

    /** @param  int|null  $category  the page can be opened through its categories */
    public function show(int $id, ?int $category): View
    {
        $store = $this->shop->store();
        $product = Products::get($id, $this->shop->group(), $store, self::PARTS) ?? abort(404);
        $this->widgets->on('catalog_product_view', "catalog_product_view_type_{$product['type']}", "catalog_product_view_id_{$id}");
        $parents = $category ? [...Categories::parents($category, $store), Categories::get($category, $store)] : [];

        return view('product', [
            'seo' => $this->seo($product, $parents),
            'product' => $product,
            'gallery' => $product['gallery'],
            'choice' => $product['type'] === 'configurable' ? $this->choices->of($product) : null,
            'grouped' => $product['grouped'],
            'attributes' => $product['attributes'],
            'options' => $product['options'],
            // to count the price with the options in the browser
            'money' => ['price' => (float) $product['price'], 'rate' => $this->shop->rate(), 'currency' => $this->shop->currency(), 'locale' => str_replace('_', '-', $this->shop->view()['locale'])],
            'reviews' => Reviews::list($id, store: $store),
            'ratings' => Reviews::ratings($store),
            'related' => $product['related'],
            'upsell' => $product['upsell'],
            'parents' => $parents,
        ]);
    }

    private function seo(array $product, array $parents): array
    {
        $path = (string) $product['url'];
        $picture = fn (string $image) => url(Pictures::url($image));

        return $this->head->of($path, 'product', (int) $product['id'], [
            'type' => 'product',
            'image' => $product['image'] ? $picture($product['image']) : null,
            'data' => [
                Seo::product($product, $this->shop->address($path), $this->shop->currency(), $this->shop->rate(), $this->shop->store(), $picture),
                $this->head->breadcrumbs([...$parents, $product]),
            ],
        ]);
    }
}
