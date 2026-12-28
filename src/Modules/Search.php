<?php

namespace Laragento\Modules;

use Laragento\Search\DatabaseEngine;
use Laragento\Search\PostgresEngine;
use Laragento\Search\SearchEngine;
use Laragento\Search\SearchQuery;

/**
 * Search: Search::products('black jacket', ['price' => [20, 60]])
 *
 * The first engine that is ready answers: yours from Search::using(), then the index of Postgres Search when the shop has it,
 * then the simple search, which works in every MySQL and Postgres. The answer always has the same form.
 */
class Search extends Module
{
    private static ?SearchEngine $own = null;

    /** @return array the same as Categories::products() */
    public static function products(
        string $text, array $filters = [], string $sort = 'position', int $page = 1, int $perPage = 12,
        int $group = 0, int|string|null $store = null, string|array|\Laragento\Fields|null $fields = null
    ): array {
        $storeId = static::storeId($store);

        // an engine of your own may give more than it was asked for
        return \Laragento\Fields::of($fields)->pick(
            static::engine($storeId)->products(new SearchQuery($text, $storeId, $filters, $sort, $page, $perPage, $group, $fields))
        );
    }

    /** @return int[] the best is first */
    public static function ids(string $text, int|string|null $store = null): array
    {
        $storeId = static::storeId($store);

        return static::engine($storeId)->ids($text, $storeId);
    }

    /** The engine that answers for this store view */
    public static function engine(int|string|null $store = null): SearchEngine
    {
        $storeId = static::storeId($store);
        foreach ([self::$own, new PostgresEngine] as $engine) {
            if ($engine?->isReady($storeId)) {
                return $engine;
            }
        }

        return new DatabaseEngine;
    }

    /** Your own engine goes first; null removes it */
    public static function using(?SearchEngine $engine): void
    {
        self::$own = $engine;
    }
}
