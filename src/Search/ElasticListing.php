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
     *   "counts" is code => [option => number of products], for a chosen filter without its own choice
     */
    public function find(
        array $query, array $position, array $attributes, array $filters, string $sort, int $page, int $perPage, int $group, int $storeId, bool $withCounts = true
    ): ?array {
        $server = ElasticServer::make();
        $price = "price_{$group}_{$this->websiteId($storeId)}";
        $order = $this->order($sort, $position, $price);
        if ($order === null || $page * $perPage > self::DEPTH || ! $server->isUsed()) {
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
        $groups = [
            'price' => ['filter' => $without('price'), 'aggs' => ['price' => ['stats' => ['field' => $price]]]],
            'all' => ['filter' => $without(null), 'aggs' => $withCounts ? array_map($count, array_combine($codes = array_keys(array_diff_key($attributes, $chosen)), $codes)) : []],
        ];
        foreach ($withCounts ? array_intersect_key($attributes, $chosen) : [] as $code => $attribute) {
            $groups["own_{$code}"] = ['filter' => $without($code), 'aggs' => [$code => $count($code)]];
        }
        $question = [
            'size' => $perPage, 'from' => ($page - 1) * $perPage, '_source' => false, 'track_total_hits' => true,
            'query' => $query, 'post_filter' => $without(null), 'sort' => $order,
            'aggs' => array_map(fn ($one) => array_filter($one), $groups) + ['found' => ['filter' => ['match_all' => (object) []]]],
        ];
        $answer = $server->send('POST', $server->alias($storeId).'/_search', $question);
        $found = $answer['aggregations'] ?? null;
        // nothing at all is also the answer of an index that is not filled
        if (! $found || ! isset($answer['hits']['hits']) || ! $found['found']['doc_count'] || ($found['price']['doc_count'] && ! $found['price']['price']['count'])) {
            return null;
        }
        $total = (int) $found['all']['doc_count'];
        $pages = max(1, (int) ceil($total / max(1, $perPage)));
        if ($page > $pages) {
            return $this->find($query, $position, $attributes, $filters, $sort, $pages, $perPage, $group, $storeId, $withCounts);
        }
        $counts = [];
        foreach ($withCounts ? array_keys($attributes) : [] as $code) {
            foreach ($found[isset($chosen[$code]) ? "own_{$code}" : 'all'][$code]['buckets'] as $bucket) {
                $counts[$code][(int) $bucket['key']] = (int) $bucket['doc_count'];
            }
        }

        return [
            'ids' => array_map(fn (array $hit) => (int) $hit['_id'], $answer['hits']['hits']), 'total' => $total, 'page' => $page, 'pages' => $pages, 'counts' => $counts,
            'price' => ['min' => $found['price']['price']['min'] ?? null, 'max' => $found['price']['price']['max'] ?? null],
        ];
    }

    /** @return array|null null for what the index has no order of */
    protected function order(string $sort, array $position, string $price): ?array
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $order = match (ltrim($sort, '-')) {
            'position' => $direction === 'asc' ? $position : null,
            'price' => [[$price => ['order' => $direction, 'missing' => '_last']]],
            'name' => [['name.sort_name' => ['order' => $direction]]],
            default => null,
        };

        // many products have the same position; without this one could be on two pages and another on none
        return $order === null ? null : [...$order, ['_id' => 'asc']];
    }

    protected function range(string $price, array $wanted): array
    {
        [$from, $to] = array_pad(array_values($wanted), 2, null);

        return ['range' => [$price => array_filter(
            ['gte' => is_numeric($from) ? $from - 0.0001 : null, 'lte' => is_numeric($to) ? $to + 0.0001 : null], fn ($one) => $one !== null
        ) ?: ['gte' => 0]]];
    }
}
