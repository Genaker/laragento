<?php

namespace Laragento\Search;

use Laragento\Fields;

/** What a customer asks for */
final class SearchQuery
{
    /**
     * @param array $filters ['color' => [49, 50], 'price' => [20, 60]]
     * @param string|string[]|Fields|null $fields only these fields of the answer, see Categories::products()
     */
    public function __construct(
        public readonly string $text,
        public readonly int $storeId,
        public readonly array $filters = [],
        public readonly string $sort = 'position',
        public readonly int $page = 1,
        public readonly int $perPage = 12,
        public readonly int $group = 0,
        public readonly string|array|Fields|null $fields = null,
    ) {
    }
}
