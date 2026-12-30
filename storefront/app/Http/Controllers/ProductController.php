<?php

namespace App\Http\Controllers;

use App\Choices;
use App\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Catalog;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Stock;

class ProductController
{
    private const MOST = 36;

    public function __construct(
        protected Shop $shop,
        protected Catalog $catalog,
        protected Products $products,
        protected Reviews $reviews,
        protected Stock $stock,
    ) {}

    /** Colors and sizes for the products of a list; the page asks for them after it is shown */
    public function swatches(Request $request, Choices $choices): JsonResponse
    {
        [$group, $store] = [$this->shop->group(), $this->shop->store()];
        $ids = array_slice(array_map('intval', explode(',', $request->string('ids'))), 0, self::MOST);
        $cards = array_filter($this->products->cards($ids, $group, $store, 'id,type'), fn ($card) => $card['type'] === 'configurable');

        return response()->json(collect($this->products->load($cards, ['configurations', 'swatches'], $group, $store))
            ->mapWithKeys(fn ($card) => [$card['id'] => $choices->of($card)])->all());
    }

    /** How many are left, for a product and its variants. The page asks for it, so a ready page from the cache has the numbers of now too */
    public function stock(int $id): JsonResponse
    {
        $store = $this->shop->store();
        $mode = config('store.quantity');
        abort_if($mode === 'no' || ! $this->products->cards([$id], $this->shop->group(), $store, 'id'), 404);
        $ids = [$id, ...$this->catalog->children([$id], 'configurable', $store)[$id] ?? []];
        $stock = $this->stock->many($ids, $store);
        $sources = $mode === 'warehouses' ? $this->stock->sources($ids, $store) : [];

        return response()->json(array_map(fn ($one, $id) => [
            'id' => $id,
            'qty' => $one['in_stock'] ? $one['qty'] : null,
            'sources' => $one['in_stock'] ? array_map(fn ($source) => ['name' => $source['name'], 'qty' => $source['qty']], $sources[$id] ?? []) : [],
        ], $stock, array_keys($stock)));
    }

    public function review(Request $request, int $id): RedirectResponse
    {
        $this->reviews->add($id, $request->string('title'), $request->string('text'), $request->string('nickname'),
            array_filter((array) $request->input('stars')), $this->shop->customer(), $this->shop->store());

        return back()->with('message', __('You submitted your review for moderation.'));
    }
}
