<?php

namespace Laragento\Search;

use Laragento\Modules\Categories;
use Laragento\Modules\Module;

/** An engine that finds only the IDs: filters, prices and pages come from the tables of Magento. Another one can do it all itself. */
abstract class Engine extends Module implements SearchEngine
{
    public function products(SearchQuery $query): array
    {
        return Categories::make()->list(
            $this->ids($query->text, $query->storeId), $query->filters, $query->sort, $query->page, $query->perPage, $query->group, $query->storeId,
            $query->fields
        );
    }
}
