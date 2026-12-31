<?php

namespace Laragento\GraphQl\Data;

use Laragento\Models\Quote;
use Laragento\Modules\Module;

/** The lines of a cart as Magento has saved them */
class CartRows extends Module
{
    /** @return object[] the lines of a cart, with "variant" (the product inside) and "choice" (attribute => option) */
    public function cartLines(int $cart): array
    {
        $rows = $this->table('quote_item')->where('quote_id', $cart)->orderBy('item_id')->get();
        $chosen = [];
        foreach ($this->table('quote_item_option')->whereIntegerInRaw('item_id', $rows->pluck('item_id')->all())
            ->whereIn('code', ['attributes', 'selection_id', 'bundle_selection_attributes', 'downloadable_link_ids'])->get(['item_id', 'code', 'value']) as $one) {
            $chosen[$one->item_id][$one->code] = $one->value;
        }
        $inside = $rows->whereNotNull('parent_item_id')->groupBy('parent_item_id');

        return $rows->whereNull('parent_item_id')->map(function ($row) use ($chosen, $inside) {
            $own = $chosen[$row->item_id] ?? [];
            $parts = $inside[$row->item_id] ?? collect();
            $row->variant = $row->product_type === 'configurable' && $parts->isNotEmpty() ? (int) $parts->first()->product_id : null;
            $row->choice = json_decode($own['attributes'] ?? '', true) ?: [];
            $row->links = array_map('intval', array_filter(explode(',', $own['downloadable_link_ids'] ?? '')));
            // what is in the bundle, with its price: Magento keeps both with the part
            $row->parts = $row->product_type === 'bundle' ? $parts->map(fn ($part) => ['selection' => (int) ($chosen[$part->item_id]['selection_id'] ?? 0), 'name' => $part->name]
                + (json_decode($chosen[$part->item_id]['bundle_selection_attributes'] ?? '', true) ?: []))->values()->all() : [];

            return $row;
        })->values()->all();
    }

    /** @return array|null what Magento has counted for a cart with a bundle, as Checkout::totals(); null when there is no bundle */
    public function bundleSums(Quote $cart): ?array
    {
        if (! $this->table('quote_item')->where('quote_id', $cart->entity_id)->where('product_type', 'bundle')->exists()) {
            return null;
        }
        $rows = $this->table('quote_address')->where('quote_id', $cart->entity_id)->get();
        $sum = fn (string $column) => (float) $rows->sum(fn ($row) => (float) $row->$column);

        return ['discount_labels' => array_filter($rows->pluck('discount_description')->all()), 'currency' => [
            'subtotal' => (float) $cart->subtotal, 'subtotal_with_tax' => $sum('subtotal_incl_tax') ?: (float) $cart->subtotal, 'discount' => abs($sum('discount_amount')),
            'shipping' => $sum('shipping_amount'), 'shipping_with_tax' => $sum('shipping_incl_tax'), 'tax' => $sum('tax_amount'), 'total' => (float) $cart->grand_total,
        ]];
    }

    /** @return array<int, array<int, int>> line of a cart => [ID of the option of the product => ID of the row] */
    public function cartOptionRows(array $lines): array
    {
        $found = [];
        foreach ($this->table('quote_item_option')->whereIntegerInRaw('item_id', $lines)->where('code', 'like', 'option%')->get(['option_id', 'item_id', 'code']) as $row) {
            $found[(int) $row->item_id][(int) substr($row->code, strlen('option_'))] = (int) $row->option_id;
        }

        return $found;
    }
}
