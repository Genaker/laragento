<?php

namespace Laragento\Relations;

use Closure;
use Illuminate\Support\Collection;
use Laragento\Modules\Categories;

/** The categories around this one, only those that are on: CatalogCategoryEntity::with(['parents', 'children']) */
trait HasCategoryParts
{
    /** From the top one: the breadcrumbs. Each has id, name, url */
    public function parents(): Part
    {
        return $this->categories(fn (array $ids, int $group, ?int $storeId) => Categories::make()->parentsOf($ids, $storeId));
    }

    /** Right under this one */
    public function children(): Part
    {
        return $this->categories(fn (array $ids, int $group, ?int $storeId) => Categories::make()->childrenOf($ids, $storeId));
    }

    private function categories(Closure $read): Part
    {
        return new Part($this, fn (...$for) => array_map(fn ($one) => new Collection($one), $read(...$for)));
    }
}
