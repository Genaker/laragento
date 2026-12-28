<?php

namespace Laragento\Search;

/**
 * The simple search, for MySQL and Postgres, without any index
 *
 * Every word must be in the name, the SKU, the description or another attribute with "Use in Search". The colors and sizes of
 * a configurable product are found by the names of what is inside it. It reads all the texts, so it is for shops with thousands
 * of products.
 */
class DatabaseEngine extends Engine
{
    private const WORDS = 8;

    public function isReady(int $storeId): bool
    {
        return true;
    }

    public function ids(string $text, int $storeId): array
    {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-_.]*/u', mb_strtolower($text), $words);
        $words = array_slice(array_unique($words[0]), 0, self::WORDS);
        if (mb_strlen(implode('', $words)) < 2) {
            return [];
        }
        $attributes = static::table('eav_attribute as a')->join('catalog_eav_attribute as c', 'c.attribute_id', '=', 'a.attribute_id')
            ->where('c.is_searchable', 1)->whereIn('a.backend_type', ['varchar', 'text'])
            ->whereIn('a.frontend_input', ['text', 'textarea'])->get(['a.attribute_id', 'a.attribute_code', 'a.backend_type']);
        $score = null;
        foreach ($words as $word) {
            $found = static::withParents(static::find($word, $attributes, $storeId));
            // every word must be found
            $score = $score === null ? $found : array_intersect_key($score, $found);
            foreach ($score as $id => $points) {
                $score[$id] = $points + ($word === $words[0] ? 0 : $found[$id]);
            }
        }
        $ids = array_keys($score);
        usort($ids, fn ($a, $b) => [$score[$b], $a] <=> [$score[$a], $b]);

        return $ids;
    }

    /** @return array<int, int> ID => points: a word in the name is worth more than in the description */
    private static function find(string $word, \Illuminate\Support\Collection $attributes, int $storeId): array
    {
        // "jackets" finds a jacket
        $stem = mb_strlen($word) > 3 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss') ? mb_substr($word, 0, -1) : $word;
        $like = '%'.addcslashes($stem, '%_\\').'%';
        $points = static::table('catalog_product_entity')->whereRaw('LOWER(sku) LIKE ?', [$like])
            ->pluck('entity_id')->mapWithKeys(fn ($id) => [(int) $id => 8])->all();
        foreach ($attributes->groupBy('backend_type') as $type => $list) {
            $nameId = $list->firstWhere('attribute_code', 'name')?->attribute_id;
            $table = "catalog_product_entity_{$type}";
            $rows = static::table("{$table} as v")->whereIntegerInRaw('v.attribute_id', $list->pluck('attribute_id')->all())
                ->whereRaw('LOWER(v.value) LIKE ?', [$like])
                ->where(fn ($own) => $own->where('v.store_id', $storeId)
                    ->orWhere(fn ($default) => $default->where('v.store_id', 0)
                        ->whereNotExists(fn ($other) => $other->from("{$table} as o")->whereColumn('o.entity_id', 'v.entity_id')
                            ->whereColumn('o.attribute_id', 'v.attribute_id')->where('o.store_id', $storeId))))
                ->get(['v.entity_id', 'v.attribute_id']);
            foreach ($rows as $row) {
                $points[$row->entity_id] = max($points[$row->entity_id] ?? 0, $row->attribute_id === $nameId ? 10 : 1);
            }
        }

        return $points;
    }

    /** A product inside a configurable one has no page, its parent is shown */
    private static function withParents(array $points): array
    {
        foreach (array_chunk(array_keys($points), 5000) as $ids) {
            foreach (static::table('catalog_product_super_link')->whereIntegerInRaw('product_id', $ids)->get(['product_id', 'parent_id']) as $link) {
                $points[$link->parent_id] = max($points[$link->parent_id] ?? 0, $points[$link->product_id]);
            }
        }

        return $points;
    }
}
