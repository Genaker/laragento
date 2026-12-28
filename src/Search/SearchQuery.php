<?php

namespace Laragento\Search;

/** What a customer asks for */
final class SearchQuery
{
    /** @param array $filters ['color' => [49, 50], 'price' => [20, 60]] */
    public function __construct(
        public readonly string $text,
        public readonly int $storeId,
        public readonly array $filters = [],
        public readonly string $sort = 'position',
        public readonly int $page = 1,
        public readonly int $perPage = 12,
        public readonly int $group = 0,
    ) {
    }
}
