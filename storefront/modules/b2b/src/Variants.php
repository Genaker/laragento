<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;

/** A color and size (a variant) and its configurable products: what is set for the product works for its variants */
class Variants
{
    /** @return array<int, int[]> ID of a variant => IDs of its configurable products */
    public function parents(array $ids): array
    {
        $parents = [];
        foreach (DB::table('catalog_product_super_link')->whereIntegerInRaw('product_id', $ids)->get(['product_id', 'parent_id']) as $row) {
            $parents[(int) $row->product_id][] = (int) $row->parent_id;
        }

        return $parents;
    }

    /** The products themselves and their configurable products, each once. @return int[] */
    public function withParents(array $ids, array $parents): array
    {
        return array_values(array_unique([...$ids, ...array_merge([], ...array_values($parents))]));
    }
}
