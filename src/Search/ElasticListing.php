<?php

namespace Laragento\Search;

use Laragento\Modules\Module;

/**
 * One page of products with the counts of all filters, from the index of Magento in Elasticsearch or OpenSearch with one request, as Magento does it.
 * The values of the variants are in the document of their configurable product already, so nobody has to read and merge them:
 *
 * Categories::make()->using(new ElasticListing);
 *
 * Only the IDs and the counts are from here; names, prices and stock of the cards are read as always. The index is as current as Magento's
 * indexer keeps it. When it cannot answer, find() gives null and the tables are read.
 */
class ElasticListing extends Module
{
    /** Elasticsearch does not go deeper into a list */
    private const DEPTH = 10000;

    /** So many options of one filter */
    private const OPTIONS = 1000;

    /**
     * @param array $query a clause of Elasticsearch: which products, without the filters of the customer
     * @param array<int, array> $position how these products are sorted by themselves, for the sort "position"
     * @param array<string, array> $attributes the attributes that are filters, code => anything
     * @return array{ids: int[], total: int, page: int, pages: int, counts: array, price: array{min: ?float, max: ?float}}|null
     *   "more" is what $more has asked for: "steps", "categories" and "narrowed" (counts, as "counts" is), see Categories.
     *   "counts" is code => [option => number of products], for a chosen filter without its own choice
     */
    public function find(
        array $query, array $position, array $attributes, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, bool $withCounts = true, array $more = []
    ): ?array {
        return $this->findMany([[$query, $position]], $attributes, $filters, $sort, $page, $perPage, $group, $storeId, $withCounts, $more)[0];
    }

    /**
     * The same for several lists with one request, such as all categories of a home page
     *
     * @param array<int|string, array{0: array, 1: array}> $lists the query and the position of each
     * @return array<int|string, array|null> with the same keys
     */
    public function findMany(
        array $lists, array $attributes, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, bool $withCounts = true, array $more = []
    ): array {
        $server = ElasticServer::make();
        $questions = $server->isUsed() ? array_filter(array_map(
            fn (array $list) => $this->question($list[0], $list[1], $attributes, $filters, $sort, $page, $perPage, $group, $storeId, $withCounts, $more), $lists
        )) : [];
        $path = $server->alias($storeId);
        if (count($questions) > 1) {
            $lines = implode('', array_map(fn (array $one) => "{}\n".json_encode($one)."\n", $questions));
            $answers = $server->send('POST', "{$path}/_msearch", $lines)['responses'] ?? [];
            $answers = count($answers) === count($questions) ? array_combine(array_keys($questions), $answers) : [];
        } else {
            $answers = array_map(fn (array $one) => $server->send('POST', "{$path}/_search", $one), $questions);
        }
        $found = [];
        foreach ($lists as $key => $list) {
            $one = $this->answer($answers[$key] ?? null, $attributes, $filters, $page, $perPage, $withCounts, $more);
            // there are not so many pages: the last one
            $found[$key] = $one && $page > $one['pages']
                ? $this->find($list[0], $list[1], $attributes, $filters, $sort, $one['pages'], $perPage, $group, $storeId, $withCounts, $more) : $one;
        }

        return $found;
    }

    private function question(
        array $query, array $position, array $attributes, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, bool $withCounts, array $more
    ): ?array {
        $price = "price_{$group}_{$this->websiteId($storeId)}";
        $order = $this->order($sort, $position, $price);
        if ($order === null || $page * $perPage > self::DEPTH) {
            return null;
        }
        $chosen = [];
        foreach ($filters as $code => $wanted) {
            $chosen[$code] = $code === 'price' ? $this->range($price, (array) $wanted)
                : ['terms' => [$code => array_values(array_map('intval', (array) $wanted))]];
        }
        // all filters but one: the chosen options of an attribute do not hide its other options
        $without = fn (?string $except) => ['bool' => ['filter' => array_values(array_diff_key($chosen, [(string) $except => 1]))]];
        $count = fn (string $code) => ['terms' => ['field' => $code, 'size' => self::OPTIONS]];
        $isNarrowed = in_array('narrowed', $more, true);
        $codes = array_keys($isNarrowed ? $attributes : ($withCounts ? array_diff_key($attributes, $chosen) : []));
        $groups = [
            'price' => ['filter' => $without('price'), 'aggs' => ['price' => ['stats' => ['field' => $price]]]],
            'all' => ['filter' => $without(null), 'aggs' => array_map($count, array_combine($codes, $codes))],
        ];
        // the names are not the ones of attributes
        $groups['all']['aggs'] += array_intersect_key([
            '#steps' => ['histogram' => ['field' => $price, 'interval' => 1, 'min_doc_count' => 1]], '#categories' => $count('category_ids'),
        ], array_flip(array_map(fn (string $one) => "#{$one}", $more)));
        foreach ($withCounts ? array_intersect_key($attributes, $chosen) : [] as $code => $attribute) {
            $groups["own_{$code}"] = ['filter' => $without($code), 'aggs' => [$code => $count($code)]];
        }
        return [
            'size' => $perPage, 'from' => ($page - 1) * $perPage, '_source' => false, 'track_total_hits' => true,
            'query' => $query, 'post_filter' => $without(null), 'sort' => $order,
            'aggs' => array_map(fn ($one) => array_filter($one), $groups) + ['found' => ['filter' => ['match_all' => (object) []]]],
        ];
    }

    private function answer(?array $answer, array $attributes, array $filters, int $page, int $perPage, bool $withCounts, array $more): ?array
    {
        $found = $answer['aggregations'] ?? null;
        // nothing at all is also the answer of an index that is not filled
        if (! $found || ! isset($answer['hits']['hits']) || ! $found['found']['doc_count'] || ($found['price']['doc_count'] && ! $found['price']['price']['count'])) {
            return null;
        }
        $total = (int) $found['all']['doc_count'];
        $pages = max(1, (int) ceil($total / max(1, $perPage)));
        $counts = [];
        $isNarrowed = in_array('narrowed', $more, true);
        $codes = $isNarrowed ? array_keys($attributes) : [];
        $others = array_values(array_diff($more, ['narrowed']));
        foreach ($withCounts ? array_keys($attributes) : [] as $code) {
            foreach ($found[isset($filters[$code]) ? "own_{$code}" : 'all'][$code]['buckets'] as $bucket) {
                $counts[$code][(int) $bucket['key']] = (int) $bucket['doc_count'];
            }
        }

        return [
            'ids' => array_map(fn (array $hit) => (int) $hit['_id'], $answer['hits']['hits']), 'total' => $total, 'page' => $page, 'pages' => $pages, 'counts' => $counts,
            'more' => ($isNarrowed ? ['narrowed' => array_map(fn (string $code) => array_column($found['all'][$code]['buckets'], 'doc_count', 'key'), array_combine($codes, $codes))] : [])
                + array_combine($others, array_map(fn (string $one) => array_column(array_map(
                fn (array $bucket) => ['key' => (int) $bucket['key'], 'count' => (int) $bucket['doc_count']], $found['all']["#{$one}"]['buckets']), 'count', 'key'), $others)),
            'price' => ['min' => $found['price']['price']['min'] ?? null, 'max' => $found['price']['price']['max'] ?? null],
        ];
    }

    /** @return array|null null for what the index has no order of */
    protected function order(string $sort, array $position, string $price): ?array
    {
        [$sort, $ties] = explode(',', "{$sort},id");
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $order = match (ltrim($sort, '-')) {
            'position' => $direction === 'asc' ? $position : null,
            'price' => [[$price => ['order' => $direction, 'missing' => '_last']]],
            'name' => [['name.sort_name' => ['order' => $direction]]],
            default => null,
        };

        // many products have the same position; without this one could be on two pages and another on none
        return $order === null ? null : [...$order, self::byId($ties === '-id' ? 'desc' : 'asc')];
    }

    /** The ID in the index is a text, where 10 is before 2. This is how Magento sorts it as a number */
    public static function byId(string $direction): array
    {
        return ['_script' => ['type' => 'number', 'script' => ['lang' => 'painless', 'source' => "Long.parseLong(doc['_id'].value)"], 'order' => $direction]];
    }

    protected function range(string $price, array $wanted): array
    {
        [$from, $to] = array_pad(array_values($wanted), 2, null);

        return ['range' => [$price => array_filter(
            ['gte' => is_numeric($from) ? $from - 0.0001 : null, 'lte' => is_numeric($to) ? $to + 0.0001 : null], fn ($one) => $one !== null
        ) ?: ['gte' => 0]]];
    }
}
