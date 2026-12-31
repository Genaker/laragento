<?php

namespace Laragento\Search;

use Laragento\Modules\Categories;

/**
 * The index that Magento keeps in Elasticsearch or OpenSearch, read without Magento
 *
 *   Search::make()->using(new ElasticEngine);                 // the address from the settings of Magento
 *   ElasticServer::make()->at('http://opensearch:9200');      // when this application sees the server at another address
 *
 * Magento fills the index, as before; ElasticIndexer does the same without Magento. It answers when Stores > Configuration > Catalog > Catalog Search has Elasticsearch or OpenSearch.
 * Only the products are found here, the best first: the filters, the prices and the stock come from the tables, as with every engine.
 * When the server does not answer, the simple search does.
 */
class ElasticEngine extends Engine
{
    private const LIMIT = 1000;

    /** As in Magento: a word in the SKU or in the name is worth more than in the other texts */
    private const FIELDS = ['_search', 'name^5', 'sku^6'];

    public function isReady(int $storeId): bool
    {
        return ElasticServer::make()->isUsed();
    }

    public function ids(string $text, int $storeId): array
    {
        $text = trim(mb_scrub($text, 'UTF-8'));
        if (mb_strlen($text) < 2) {
            return [];
        }
        // products with all the words; when there are none, with any of them
        $found = $this->find($text, 'and', $storeId);
        if ($found === [] && preg_match('/\s/', $text)) {
            $found = $this->find($text, 'or', $storeId);
        }

        return $found ?? (new DatabaseEngine)->ids($text, $storeId);
    }

    /** With Categories::using() the filters are counted there too; otherwise only the products are found here */
    public function products(SearchQuery $query): array
    {
        $text = trim(mb_scrub($query->text, 'UTF-8'));
        foreach (mb_strlen($text) < 2 ? [] : ['and', 'or'] as $operator) {
            $found = Categories::make()->indexed($this->words($text, $operator), ['_score'],
                $query->filters, $query->sort, $query->page, $query->perPage, $query->group, $query->storeId, $query->fields);
            if ($found) {
                return $found;
            }
        }

        return parent::products($query);
    }

    protected function words(string $text, string $operator): array
    {
        return ['bool' => [
            'must' => ['multi_match' => ['query' => $text, 'fields' => self::FIELDS, 'operator' => $operator]],
            // "Search" and "Catalog, Search"
            'filter' => ['terms' => ['visibility' => [3, 4]]],
        ]];
    }

    /** @return int[]|null null when the server has not answered */
    protected function find(string $text, string $operator, int $storeId): ?array
    {
        $answer = $this->ask(ElasticServer::make()->alias($storeId).'/_search', [
            'size' => self::LIMIT,
            '_source' => false,
            'query' => $this->words($text, $operator),
            'sort' => ['_score', ElasticListing::byId('asc')],
        ]);

        return isset($answer['hits']['hits']) ? array_map(fn (array $hit) => (int) $hit['_id'], $answer['hits']['hits']) : null;
    }

    /** @return array|null null when the server has not answered */
    protected function ask(string $path, array $question): ?array
    {
        return ElasticServer::make()->send('POST', $path, $question);
    }
}
