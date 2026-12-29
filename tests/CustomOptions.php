<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;

/** Customizable options for a product, which the demo shop does not have */
trait CustomOptions
{
    /**
     * @param array $values of [title, price, sku] for a list
     * @return int ID of the option
     */
    protected function customOption(string $sku, string $title, string $type = 'field', float $price = 0, array $more = [], array $values = []): int
    {
        $product = (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
        $more += ['is_require' => 0, 'price_type' => 'fixed'];
        DB::table('catalog_product_entity')->where('entity_id', $product)
            ->update(['has_options' => 1] + ($more['is_require'] ? ['required_options' => 1] : []));
        $id = DB::table('catalog_product_option')->insertGetId([
            'product_id' => $product, 'type' => $type, 'sort_order' => DB::table('catalog_product_option')->where('product_id', $product)->count(),
        ] + array_diff_key($more, ['price_type' => 1]), 'option_id');
        DB::table('catalog_product_option_title')->insert(['option_id' => $id, 'store_id' => 0, 'title' => $title]);
        if (! $values) {
            DB::table('catalog_product_option_price')->insert(['option_id' => $id, 'store_id' => 0, 'price' => $price, 'price_type' => $more['price_type']]);
        }
        foreach ($values as $place => [$name, $cost, $code]) {
            $value = DB::table('catalog_product_option_type_value')->insertGetId(['option_id' => $id, 'sku' => $code, 'sort_order' => $place], 'option_type_id');
            DB::table('catalog_product_option_type_title')->insert(['option_type_id' => $value, 'store_id' => 0, 'title' => $name]);
            DB::table('catalog_product_option_type_price')->insert(['option_type_id' => $value, 'store_id' => 0, 'price' => $cost, 'price_type' => $more['price_type']]);
        }
        Cache::make()->clear();

        return $id;
    }

    /** A ticket or a service: a simple product of the demo shop that needs no delivery now */
    protected function makeVirtual(string $sku): void
    {
        DB::table('catalog_product_entity')->where('sku', $sku)->update(['type_id' => 'virtual']);
        Cache::make()->clear();
    }
}
