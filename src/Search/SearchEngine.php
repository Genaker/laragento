<?php

namespace Laragento\Search;

/** What finds the products. The rest of the code asks only Laragento\Modules\Search and does not know which engine works. */
interface SearchEngine
{
    /** Can it answer for this store view? If not, the next engine is asked */
    public function isReady(int $storeId): bool;

    /** @return int[] IDs of the products with these words, the best first */
    public function ids(string $text, int $storeId): array;

    /** @return array one page of products with filters, the same as Categories::products() gives */
    public function products(SearchQuery $query): array;
}
