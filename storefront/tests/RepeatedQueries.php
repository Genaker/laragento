<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;

/** Finds the "N+1" problem: a list that asks the database again for each of its products */
trait RepeatedQueries
{
    /** @param int $most the same query can be there a few times: for the products, for their variants, for the related ones */
    protected function assertNoRepeatedQueries(\Closure $request, int $most = 4): void
    {
        // only the settings are kept: a page or a product from the cache would hide its queries
        Cache::make()->using(Cache::make()->store(), types: [Cache::CONFIG]);
        $request();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();
        // the same query with other IDs is the same query
        $queries = array_count_values(preg_replace('/\([\d\s,?]+\)|\b\d+\b/', '?', array_column(DB::getQueryLog(), 'query')));

        $this->assertNotEmpty($queries, 'The answer is from a cache');
        $this->assertSame([], array_filter($queries, fn (int $times) => $times > $most), 'N+1: these queries are repeated');
    }
}
