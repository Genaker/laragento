<?php

namespace Laragento\Search;

use Laragento\Modules\Module;
use Laragento\Modules\Settings;

/**
 * The Elasticsearch or OpenSearch of the shop: where it is, what its indexes are called, one request to it.
 * Everything is from Stores > Configuration > Catalog > Catalog Search of Magento. PHP itself makes the requests, no client library is needed.
 */
class ElasticServer extends Module
{
    /** The values of the setting "Search Engine" that are Elasticsearch or OpenSearch */
    private const ENGINES = ['opensearch', 'elasticsearch', 'elasticsearch5', 'elasticsearch7', 'elasticsearch8'];

    /** "http://host:9200" when this application sees the server at another address than Magento does */
    private ?string $address = null;

    private float $seconds = 2.0;

    public function at(?string $address, float $seconds = 2.0): void
    {
        $this->address = $address;
        $this->seconds = $seconds;
    }

    /** Does Magento search there? */
    public function isUsed(): bool
    {
        return in_array($this->setting('engine'), self::ENGINES, true);
    }

    /** The alias of the products of a store view, as Magento names it: "magento2_product_1" */
    public function alias(int $storeId): string
    {
        return $this->setting('index_prefix', 'magento2')."_product_{$storeId}";
    }

    /**
     * @param  array|string|null  $body  an array is sent as JSON, a string as lines of JSON (for "_bulk")
     * @return array|null null when there is no answer
     */
    public function send(string $method, string $path, array|string|null $body = null, ?float $seconds = null): ?array
    {
        $headers = ['Content-Type: '.(is_string($body) ? 'application/x-ndjson' : 'application/json')];
        if ($this->setting('enable_auth')) {
            $headers[] = 'Authorization: Basic '.base64_encode($this->setting('username').':'.$this->setting('password'));
        }
        $answer = @file_get_contents($this->address().'/'.ltrim($path, '/'), false, stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => is_array($body) ? json_encode($body) : (string) $body,
            'timeout' => $seconds ?? $this->seconds, 'ignore_errors' => true,
        ]]));
        $answer = $answer === false ? null : json_decode($answer, true);

        return is_array($answer) ? $answer : null;
    }

    protected function address(): string
    {
        $host = (string) $this->setting('server_hostname', 'localhost');

        return rtrim($this->address ?? (str_contains($host, '://') ? '' : 'http://').rtrim($host, '/').':'.$this->setting('server_port', 9200), '/');
    }

    /** "index_prefix" is "catalog/search/opensearch_index_prefix" when the engine is OpenSearch */
    protected function setting(string $name, mixed $default = null): mixed
    {
        $engine = Settings::make()->get('catalog/search/engine');

        return Settings::make()->get('catalog/search/'.($name === 'engine' ? $name : "{$engine}_{$name}"), $default);
    }
}
