<?php

namespace App\Pages;

use App\Head;
use App\Listing;
use App\Pictures;
use App\Shop;
use App\Widgets;
use Illuminate\Contracts\View\View;
use Laragento\Modules\Categories;
use Laragento\Modules\Content;

class CategoryPage
{
    public function __construct(
        protected Shop $shop,
        protected Widgets $widgets,
        protected Head $head,
        protected Listing $listing,
        protected Categories $categories,
        protected Content $content,
    ) {}

    public function show(int $id): View
    {
        [$group, $store] = [$this->shop->group(), $this->shop->store()];
        $category = $this->categories->get($id, $store) ?? abort(404);
        $this->widgets->on('catalog_category_view', "catalog_category_view_id_{$id}");
        $page = ['category' => $category, 'top' => $this->top($category), 'seo' => $this->seo($category)];
        // the category can show only its block
        if ($category['mode'] === 'PAGE') {
            return view('landing', $page + ['side' => $this->widgets->take('sidebar.main')]);
        }
        $this->widgets->take('sidebar.main');

        return view('listing', $page + ['title' => $category['name'], 'parents' => $category['parents'], 'position' => 'Position']
            + $this->listing->find(fn ($filters, $sort, $number, $size) => $this->categories->products($id, $filters, $sort, $number, $size, $group, $store)));
    }

    /** What the admin panel puts above the products: the widgets and the block of the category */
    protected function top(array $category): array
    {
        $block = $category['block'] && $category['mode'] !== 'PRODUCTS' ? $this->content->block($category['block'], $this->shop->store(), $this->shop->group()) : null;

        return [...$this->widgets->take('content.top'), ...$block ?? []];
    }

    protected function seo(array $category): array
    {
        $more = [
            'image' => $category['image'] ? url(app(Pictures::class)->url($category['image'])) : null,
            'data' => [$this->head->breadcrumbs([...$category['parents'], $category])],
        ];
        $page = $this->listing->page();
        // a list with filters is the same products once more; the sorting is not another page either
        $isFiltered = $this->listing->isFiltered();

        return $this->head->of((string) $category['url'], 'category', (int) $category['id'],
            $more + ($isFiltered ? ['robots' => 'NOINDEX,FOLLOW'] : []), $page > 1 && ! $isFiltered ? ['p' => $page] : []);
    }
}
