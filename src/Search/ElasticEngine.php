<?php

namespace Laragento\Search;

use Laragento\Modules\Settings;

/**
 * The index that Magento keeps in Elasticsearch or OpenSearch, read without Magento
 *
 *   Search::make()->using(new ElasticEngine);                              // the address from the settings of Magento
 *   Search::make()->using(new ElasticEngine('http://opensearch:9200'));    // when this application sees the server at another address
 *
 * Magento fills the index, as before. It answers when Stores > Configuration > Catalog > Catalog Search has Elasticsearch or OpenSearch.
 * Only the products are found here, the best first: the filters, the prices and the stock come from the tables, as with every engine.
 * When the server does not answer, the simple search does.
 */
class ElasticEngine extends Engine
{
    private const LIMIT = 1000;

    /** The setting "Search Engine" => the name of its other settings */
    private const ENGINES = ['opensearch' => 'opensearch', 'elasticsearch7' => 'elasticsearch7', 'elasticsearch8' => 'elasticsearch8', 'elasticsearch5' => 'elasticsearch5', 'elasticsearch' => 'elasticsearch'];

    /** As in Magento: a word in the SKU or in the name is worth more than in the other texts */
    private const FIELDS = ['_search', 'name^5', 'sku^6'];

    /** @param string|null $address "http://host:9200"; null takes the host and the port from the settings of Magento */
    public function __construct(private ?string $address = null, private float $seconds = 2.0) {}

    public function isReady(int $storeId): bool
    {
        return isset(self::ENGINES[Settings::make()->get('catalog/search/engine')]);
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

    /** @return int[]|null null when the server has not answered */
    protected function find(string $text, string $operator, int $storeId): ?array
    {
        $name = self::ENGINES[Settings::make()->get('catalog/search/engine')];
        $setting = fn (string $key, mixed $default = null) => Settings::make()->get("catalog/search/{$name}_{$key}", $default);
        $address = $this->address ?? (str_contains((string) $setting('server_hostname'), '://') ? '' : 'http://')
            .rtrim((string) $setting('server_hostname', 'localhost'), '/').':'.$setting('server_port', 9200);
        $answer = $this->ask(rtrim($address, '/').'/'.$setting('index_prefix', 'magento2')."_product_{$storeId}/_search", [
            'size' => self::LIMIT,
            '_source' => false,
            'query' => ['bool' => [
                'must' => ['multi_match' => ['query' => $text, 'fields' => self::FIELDS, 'operator' => $operator]],
                // "Search" and "Catalog, Search"
                'filter' => ['terms' => ['visibility' => [3, 4]]],
            ]],
            'sort' => ['_score', ['_id' => 'asc']],
        ], $setting('enable_auth') ? [(string) $setting('username'), (string) $setting('password')] : null);

        return isset($answer['hits']['hits']) ? array_map(fn (array $hit) => (int) $hit['_id'], $answer['hits']['hits']) : null;
    }

    /**
     * One request to the server, with what PHP has itself: no client library is needed for one kind of question
     *
     * @param  array{string, string}|null  $login
     * @return array|null null when there is no answer
     */
    protected function ask(string $address, array $question, ?array $login = null): ?array
    {
        $headers = ['Content-Type: application/json', ...$login ? ['Authorization: Basic '.base64_encode(implode(':', $login))] : []];
        $answer = @file_get_contents($address, false, stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => json_encode($question), 'timeout' => $this->seconds, 'ignore_errors' => true,
        ]]));
        $answer = $answer === false ? null : json_decode($answer, true);

        return is_array($answer) ? $answer : null;
    }
}
