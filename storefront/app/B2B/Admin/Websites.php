<?php

namespace App\B2B\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The switcher of the panel, as the one of Magento: "All Websites", or one whose values are before those */
class Websites
{
    /** @return array<int, string> ID => name */
    public static function list(): array
    {
        return [0 => __('All Websites')] + DB::table('store_website')->where('website_id', '>', 0)->orderBy('sort_order')->orderBy('website_id')->pluck('name', 'website_id')->all();
    }

    /** What is chosen in the address or in the form */
    public static function chosen(?Request $request = null): int
    {
        $id = ($request ?? request())->integer('website');

        return isset(self::list()[$id]) ? $id : 0;
    }
}
