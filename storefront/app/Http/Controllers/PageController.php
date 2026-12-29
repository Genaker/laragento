<?php

namespace App\Http\Controllers;

use App\Http\Middleware\PageCache;
use App\Shop;
use Illuminate\Http\Request;
use Laragento\Modules\Categories;
use Laragento\Modules\Content;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Search;
use Laragento\Modules\Seo;
use Laragento\Modules\Settings;
use Laragento\Modules\Urls;

class PageController
{
    public const SORTS = ['position' => 'Position', 'new' => 'New', 'price' => 'Price: from low to high', '-price' => 'Price: from high to low', 'name' => 'Name: A to Z'];

    public function __construct(private Shop $shop) {}

    public function home()
    {
        $page = Content::home($this->shop->store(), $this->shop->group()) ?? abort(404);
        // it is in the page already
        $this->shop->place('content');

        return view('home', ['page' => $page, 'seo' => $this->seo('', null, 0, ['data' => [Seo::shop($this->shop->address(''), $this->shop->store())]])]);
    }

    public function show(Request $request, string $path)
    {
        $found = Urls::find($path, $this->shop->store());
        if ($found === null) {
            // as in Magento, a page can be opened by its URL key without a row in url_rewrite
            return $this->page(trim($path, '/'));
        }
        if ($found['redirect'] !== null) {
            return redirect($found['redirect'], $found['code']);
        }

        return match ($found['type']) {
            'product' => $this->product($found['id'], $found['category']),
            'category' => $this->category($request, $found['id']),
            'cms-page' => $this->page($found['id']),
            default => abort(404),
        };
    }

    public function search(Request $request)
    {
        $text = $request->string('q')->trim()->toString();

        return view('listing', $this->listing(fn ($filters, $sort, $page, $size) => Search::products($text, $filters, $sort, $page, $size, $this->shop->group(), $this->shop->store()), $request) + [
            'title' => __("Search results for: ':text'", ['text' => $text]), 'parents' => [], 'category' => null, 'position' => 'Relevance',
        ]);
    }

    /** To another store view, on the same page when it is there too, or to another currency */
    public function change(Request $request)
    {
        $path = $request->string('path')->toString();
        if ($request->has('store')) {
            $path = $this->shop->changeStore($request->string('store')->toString(), $path);
        }
        if ($request->has('currency')) {
            $this->shop->changeCurrency($request->string('currency')->toString());
        }

        return redirect('/'.ltrim($path, '/\\'));
    }

    /** What is found while the visitor is typing */
    public function suggest(Request $request)
    {
        $text = $request->string('q')->trim()->toString();
        $found = Search::products($text, [], 'position', 1, 5, $this->shop->group(), $this->shop->store());

        return view('components.found', ['items' => $found['items'], 'total' => $found['total'], 'text' => $text]);
    }

    /** Colors and sizes for the products of a list; the page asks for them after it is shown */
    public function swatches(Request $request)
    {
        [$group, $store] = [$this->shop->group(), $this->shop->store()];
        $cards = Products::cards(array_slice(array_map('intval', explode(',', $request->string('ids'))), 0, 36), $group, $store);
        $result = [];
        foreach (Products::load(array_filter($cards, fn ($card) => $card['type'] === 'configurable'), ['configurations', 'swatches'], $group, $store) as $card) {
            $result[$card['id']] = $this->choice($card);
        }

        return response()->json($result);
    }

    public function review(Request $request, int $id)
    {
        Reviews::add($id, $request->string('title'), $request->string('text'), $request->string('nickname'),
            array_filter((array) $request->input('stars')), $this->shop->customer(), $this->shop->store());

        return back()->with('message', __('You submitted your review for moderation.'));
    }

    /** The pictures of Magento, when it is on this computer */
    public function media(string $path)
    {
        $root = realpath(config('store.root').'/pub/media');
        $file = $root ? realpath("{$root}/{$path}") : false;
        $isPicture = in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        if (! config('store.root') || ! $file || ! $isPicture || ! str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
            abort(404);
        }

        return response()->file($file, ['Cache-Control' => 'public, max-age=86400']);
    }

    /** A smaller picture: /img/480/catalog/product/a/b/ab.jpg.avif. The next time the web server gives the file itself */
    public function picture(int $width, string $path)
    {
        $format = pathinfo($path, PATHINFO_EXTENSION);
        $bytes = config('store.pictures') ? \App\Pictures::make(substr($path, 0, -strlen($format) - 1), $width, $format) : null;

        return $bytes === null ? abort(404) : response($bytes, 200, ['Content-Type' => "image/{$format}", 'Cache-Control' => 'public, max-age=2592000']);
    }

    private function product(int $id, ?int $category)
    {
        [$group, $store] = [$this->shop->group(), $this->shop->store()];
        $product = Products::get($id, $group, $store, ['gallery', 'configurations', 'swatches', 'attributes', 'options', 'grouped', 'related', 'upsell']) ?? abort(404);
        $this->shop->on('catalog_product_view', "catalog_product_view_type_{$product['type']}", "catalog_product_view_id_{$id}");

        $parents = $category ? [...Categories::parents($category, $store), Categories::get($category, $store)] : [];
        $picture = fn (string $image) => url(Shop::picture($image));
        // the page can be opened through its categories, but it has one address
        $url = $this->shop->address((string) $product['url']);

        return view('product', [
            'seo' => $this->seo((string) $product['url'], 'product', $id, [
                'type' => 'product', 'image' => $product['image'] ? $picture($product['image']) : null,
                'data' => [Seo::product($product, $url, $this->shop->currency(), $this->shop->rate(), $store, $picture), $this->crumbs($parents, $product)],
            ]),
            'product' => $product,
            'gallery' => $product['gallery'],
            'choice' => $product['type'] === 'configurable' ? $this->choice($product) : null,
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

    /** @return array{attributes: array, variants: array} every option with its swatch */
    private function choice(array $product): array
    {
        ['configurations' => $choice, 'swatches' => $swatches] = $product;
        foreach ($choice['attributes'] as &$attribute) {
            foreach ($attribute['options'] as &$option) {
                $option['swatch'] = $swatches[$attribute['code']][$option['id']] ?? null;
            }
        }
        foreach ($choice['variants'] as &$variant) {
            $variant['image'] = Shop::picture($variant['image']);
            $variant['amount'] = $variant['price'];
            foreach (['price', 'old_price'] as $field) {
                $variant[$field] = $variant[$field] === null ? null : $this->shop->money($variant[$field]);
            }
        }

        return $choice;
    }

    private function category(Request $request, int $id)
    {
        [$group, $store] = [$this->shop->group(), $this->shop->store()];
        $category = Categories::get($id, $store) ?? abort(404);
        // what the admin panel puts on this page: the block of the category and the widgets
        $this->shop->on('catalog_category_view', "catalog_category_view_id_{$id}");
        $top = [...$this->shop->place('content.top'), ...($category['block'] && $category['mode'] !== 'PRODUCTS' ? Content::block($category['block'], $store, $group) ?? [] : [])];
        $side = $this->shop->place('sidebar.main');
        if ($category['mode'] === 'PAGE') {
            return view('landing', ['category' => $category, 'top' => $top, 'side' => $side, 'seo' => $this->ofCategory($request, $category)]);
        }

        return view('listing', $this->listing(fn ($filters, $sort, $page, $size) => Categories::products($id, $filters, $sort, $page, $size, $this->shop->group(), $this->shop->store()), $request) + [
            'title' => $category['name'], 'parents' => $category['parents'], 'category' => $category, 'position' => 'Position', 'top' => $top,
            'seo' => $this->ofCategory($request, $category),
        ]);
    }

    /** What the head of the page tells to search engines, see components/head.blade.php */
    private function seo(string $path, ?string $type, int $id, array $more = [], array $query = []): array
    {
        return $more + [
            'robots' => Seo::robots($this->shop->store()), 'canonical' => $this->shop->address($path, $query), 'languages' => $query ? [] : $this->shop->languages($type, $id),
        ];
    }

    private function ofCategory(Request $request, array $category): array
    {
        $page = max(1, $request->integer('p', 1));
        // a list with filters is the same products once more; the sorting is not another page either
        $isFiltered = (bool) array_filter(array_keys($request->query()), fn ($name) => ! in_array($name, ['p', 'sort'], true) && ! PageCache::isCampaign((string) $name));

        return $this->seo((string) $category['url'], 'category', (int) $category['id'], [
            'image' => $category['image'] ? url(Shop::picture($category['image'])) : null, 'data' => [$this->crumbs($category['parents'], $category)],
        ] + ($isFiltered ? ['robots' => 'NOINDEX,FOLLOW'] : []), $page > 1 && ! $isFiltered ? ['p' => $page] : []);
    }

    private function crumbs(array $parents, array $last): array
    {
        $places = [$this->shop->address('') => __('Home')];
        foreach ([...$parents, $last] as $one) {
            $places[$this->shop->address((string) $one['url'])] = $one['name'];
        }

        return Seo::breadcrumbs($places);
    }

    private function listing(\Closure $products, Request $request): array
    {
        $filters = [];
        foreach ($request->except(['q', 'sort', 'p']) as $code => $value) {
            if ($code === 'price') {
                $filters[$code] = is_array($value) ? [$value['from'] ?? null, $value['to'] ?? null] : array_pad(explode('-', (string) $value, 2), 2, null);
                if (! array_filter($filters[$code], 'is_numeric')) {
                    unset($filters[$code]);
                }
            } elseif (preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
                $filters[$code] = is_array($value) ? $value : explode(',', (string) $value);
            }
        }
        if (isset($filters['price'])) {
            // the visitor thinks in the chosen currency, the catalog is in the base one
            $filters['price'] = array_map(fn ($price) => is_numeric($price) ? $price / $this->shop->rate() : null, $filters['price']);
        }
        $sort = array_key_exists($request->string('sort')->toString(), self::SORTS) ? $request->string('sort')->toString() : 'position';
        $page = max(1, $request->integer('p', 1));
        try {
            $found = $products($filters, $sort, $page, 12);
        } catch (ModuleException) {
            // ?utm_source=... is not a filter
            $found = $products([], $sort, $page, 12);
            $filters = [];
        }

        return ['found' => $found, 'filters' => $filters, 'sort' => $sort, 'sorts' => self::SORTS, 'rate' => $this->shop->rate()];
    }

    private function page(int|string $id)
    {
        $page = Content::page($id, $this->shop->store(), $this->shop->group()) ?? abort(404);
        $this->shop->on('cms_page_view', 'cms_page_view_id_'.str_replace('/', '_', $page['identifier']));

        return view('page', ['page' => $page, 'seo' => $this->seo($page['identifier'], 'cms-page', $page['id'])]);
    }
}
