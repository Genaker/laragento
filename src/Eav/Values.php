<?php

namespace Laragento\Eav;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Laragento\Models\CatalogProductEntity;
use Laragento\Modules\Documents;

/**
 * Values of attributes for many entities with one query, whatever tables they are in:
 *
 * Values::read(new CatalogProductEntity(), [1, 2], ['name', 'price'], 1) gives [1 => ['name' => 'Bag', 'price' => 34.0], 2 => ...]
 *
 * For hundreds of products it is several times faster than selectAttributes(), which looks for every value separately.
 * A value of the store wins, also an empty one, as in Magento. An attribute without a value is null.
 */
class Values
{
    /**
     * @param int[] $ids
     * @param string[] $codes
     * @return array ID => [code => value]
     */
    public static function read(Model $model, array $ids, array $codes, int $store = 0): array
    {
        $attributes = $tables = $columns = $documents = [];
        $inDocuments = $model instanceof CatalogProductEntity ? Documents::make()->codes() : [];
        foreach (array_unique($codes) as $code) {
            $attribute = Attribute::find($model, $code);
            if ($attribute->isColumn()) {
                $columns[] = $code;
            } else {
                if (isset($inDocuments[$code])) {
                    $documents[$code] = $attribute;

                    continue;
                }
                $attributes[$attribute->id] = $attribute;
                $tables[$attribute->table][] = $attribute->id;
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $result = array_fill_keys($ids, array_fill_keys($codes, null));
        foreach (array_chunk($ids, 5000) as $part) {
            $query = null;
            foreach ($tables as $table => $attributeIds) {
                $one = static::ofTable($model, $table, $part, $attributeIds, $store);
                $query = $query ? $query->unionAll($one) : $one;
            }
            foreach ($columns as $place => $column) {
                // a column has no attribute ID in the answer, but its place with a minus
                $one = $model->getConnection()->table($model->getTable())->whereIntegerInRaw('entity_id', $part)
                    ->selectRaw('entity_id, '.(-1 - $place).' as attribute_id, 0 as store_id, '.static::text($model, $column).' as value');
                $query = $query ? $query->unionAll($one) : $one;
            }
            $ofStore = [];
            foreach ($query ? $query->get() : [] as $row) {
                $attribute = $attributes[$row->attribute_id] ?? null;
                $code = $attribute ? $attribute->code : $columns[-1 - $row->attribute_id];
                if ($row->store_id) {
                    $ofStore[$row->entity_id][$code] = true;
                } elseif (isset($ofStore[$row->entity_id][$code])) {
                    continue;
                }
                $result[$row->entity_id][$code] = static::typed($attribute, $row->value);
            }
            if ($documents) {
                // the document of the store comes last and wins
                $rows = $model->getConnection()->table(Documents::TABLE)->whereIntegerInRaw('entity_id', $part)
                    ->whereIntegerInRaw('store_id', array_unique([0, $store]))->orderBy('store_id')->get(['entity_id', 'doc']);
                foreach ($rows as $row) {
                    foreach (array_intersect_key(json_decode($row->doc, true), $documents) as $code => $value) {
                        $result[$row->entity_id][$code] = static::typed($documents[$code], $value);
                    }
                }
            }
        }

        return $result;
    }

    private static function typed(?Attribute $attribute, mixed $value): mixed
    {
        return $value === null ? null : match ($attribute?->type) {
            'decimal' => (float) $value,
            'int' => (int) $value,
            'datetime' => Carbon::parse($value),
            default => $value,
        };
    }

    private static function ofTable(Model $model, string $table, array $ids, array $attributeIds, int $store): \Illuminate\Database\Query\Builder
    {
        $link = $model->getEavLinkColumn();
        $query = $model->getConnection()->table($table.' as v')->whereIntegerInRaw('v.attribute_id', $attributeIds);
        $id = 'v.entity_id';
        if ($link !== 'entity_id') {
            $id = 'e.entity_id';
            $query->join($model->getTable().' as e', 'e.'.$link, '=', 'v.'.$link);
        }
        if ($model->hasEavStores()) {
            $query->whereIntegerInRaw('v.store_id', array_unique([0, $store]));
        }

        return $query->whereIntegerInRaw($id, $ids)
            ->selectRaw("{$id}, v.attribute_id, ".($model->hasEavStores() ? 'v.store_id' : '0 as store_id').', '.static::text($model, 'v.value').' as value');
    }

    /** One type for all tables, otherwise they cannot be in one query */
    private static function text(Model $model, string $column): string
    {
        return "cast({$column} as ".($model->getConnection()->getDriverName() === 'pgsql' ? 'text' : 'char').')';
    }
}
