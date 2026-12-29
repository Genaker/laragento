<?php

namespace App\Http\Controllers;

use App\Head;
use App\Pages\CategoryPage;
use App\Pages\ProductPage;
use App\Shop;
use App\Widgets;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Laragento\Modules\Content;
use Laragento\Modules\Seo;
use Laragento\Modules\Urls;

/** What is at an address of Magento: the home page, a product, a category or a text */
class PageController
{
    public function __construct(
        protected Shop $shop,
        protected Widgets $widgets,
        protected Head $head,
        protected Content $content,
        protected Seo $seo,
        protected Urls $urls,
    ) {}

    public function home(): View
    {
        $page = $this->content->home($this->shop->store(), $this->shop->group()) ?? abort(404);
        // it is in the page already
        $this->widgets->take('content');

        return view('home', ['page' => $page, 'seo' => $this->head->of('', more: ['data' => [$this->seo->shop($this->shop->address(''), $this->shop->store())]])]);
    }

    public function show(ProductPage $product, CategoryPage $category, string $path): View|RedirectResponse
    {
        $found = $this->urls->find($path, $this->shop->store());
        if ($found === null) {
            // as in Magento, a page can be opened by its URL key without a row in url_rewrite
            return $this->text(trim($path, '/'));
        }
        if ($found['redirect'] !== null) {
            return redirect($found['redirect'], $found['code']);
        }

        return match ($found['type']) {
            'product' => $product->show($found['id'], $found['category']),
            'category' => $category->show($found['id']),
            'cms-page' => $this->text($found['id']),
            default => abort(404),
        };
    }

    protected function text(int|string $id): View
    {
        $page = $this->content->page($id, $this->shop->store(), $this->shop->group()) ?? abort(404);
        $this->widgets->on('cms_page_view', 'cms_page_view_id_'.str_replace('/', '_', $page['identifier']));

        return view('page', ['page' => $page, 'seo' => $this->head->of($page['identifier'], 'cms-page', $page['id'])]);
    }
}
