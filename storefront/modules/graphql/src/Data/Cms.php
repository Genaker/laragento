<?php

namespace Laragento\GraphQl\Data;

use Illuminate\Database\Query\Builder;
use Laragento\Modules\Module;

/** Pages and blocks of the admin panel */
class Cms extends Module
{
    /** @param string $type page or block. A text is the identifier */
    public function cms(string $type, int|string $id, int $storeId): ?object
    {
        return $this->table("cms_{$type} as c")->join("cms_{$type}_store as s", "s.{$type}_id", '=', "c.{$type}_id")
            ->where(is_int($id) ? "c.{$type}_id" : 'c.identifier', $id)->where('c.is_active', 1)->whereIn('s.store_id', [0, $storeId])
            ->orderByDesc('s.store_id')->select('c.*')->first();
    }

    /** @param array<int|string> $names IDs or identifiers @return array<int|string, object> only these that are there and are on */
    public function blocks(array $names, int $storeId): array
    {
        $ids = array_filter($names, 'is_int');
        $rows = $this->table('cms_block as c')->join('cms_block_store as s', 's.block_id', '=', 'c.block_id')->where('c.is_active', 1)->whereIn('s.store_id', [0, $storeId])
            ->where(fn (Builder $any) => $any->whereIntegerInRaw('c.block_id', $ids)->orWhereIn('c.identifier', array_map('strval', array_diff_key($names, $ids))))
            // the one of the store comes later and wins
            ->orderBy('s.store_id')->get('c.*');
        $found = $rows->keyBy('block_id')->all() + $rows->keyBy('identifier')->all();

        return array_intersect_key($found, array_flip($names));
    }
}
