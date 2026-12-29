<?php

namespace App\B2B;

use App\Shop;
use Illuminate\Support\Facades\DB;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Catalog;

/** Puts products into a cart by the ID of what is really sold: for a color and size it finds their configurable product and the choice */
class SoldProducts
{
    /** @var array<int, array{int, array<string, mixed>}|null> ID of a variant => its product and the choice */
    protected array $known = [];

    public function __construct(protected Shop $shop, protected Carts $carts, protected Catalog $catalog) {}

    public function toCart(Quote $cart, int $sold, float $qty, array $custom = []): void
    {
        $this->load([$sold]);
        [$product, $choice] = $this->known[$sold] ?? [$sold, []];
        $this->carts->add($cart, $product, $qty, $choice, $custom);
    }

    /** All at once, before many calls of toCart() */
    public function load(array $ids): void
    {
        if (! $ids = array_values(array_diff($ids, array_keys($this->known)))) {
            return;
        }
        $this->known += array_fill_keys($ids, null);
        $parents = DB::table('catalog_product_super_link')->whereIntegerInRaw('product_id', $ids)->pluck('parent_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        foreach ($parents ? $this->catalog->variantsOf($parents, $this->shop->store()) : [] as $parent => $variants) {
            foreach ($variants as $variant) {
                if (in_array($variant['id'], $ids)) {
                    $this->known[$variant['id']] ??= [(int) $parent, array_map(fn ($option) => $option['value'], $variant['choice'])];
                }
            }
        }
    }
}
