<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laragento\Modules\Tokens;
use Tests\TestCase;

/** The description for Swagger must be the same as what the API does: the addresses, the fields and their types */
class ApiDocsTest extends TestCase
{
    use DatabaseTransactions;

    private array $docs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = $this->getJson('/api/openapi.json')->assertOk()->json();
    }

    public function test_every_address_is_described(): void
    {
        $real = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || in_array($route->uri(), ['api/docs', 'api/openapi.json'], true)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $real[] = $method.' '.str_replace($method === 'POST' ? '/{id?}' : '{id?}', $method === 'POST' ? '' : '{id}', "/{$route->uri()}");
            }
        }
        $described = [];
        foreach ($this->docs['paths'] as $path => $methods) {
            foreach (array_keys($methods) as $method) {
                $described[] = strtoupper($method).' '.$path;
            }
        }
        $this->assertEqualsCanonicalizing($real, $described);
    }

    public function test_it_is_a_right_document(): void
    {
        $this->assertSame([['url' => '/']], $this->docs['servers']);
        preg_match_all('~"\\$ref":"#/components/schemas/(\w+)"~', json_encode($this->docs, JSON_UNESCAPED_SLASHES), $used);
        $this->assertSame([], array_diff($used[1], array_keys($this->docs['components']['schemas'])));
        $names = [];
        foreach ($this->docs['paths'] as $path => $methods) {
            foreach ($methods as $operation) {
                $names[] = $operation['operationId'];
                preg_match_all('/\{(\w+)}/', $path, $inPath);
                $this->assertSame($inPath[1], array_column(array_filter($operation['parameters'], fn ($one) => $one['in'] === 'path'), 'name'), $path);
            }
        }
        $this->assertSame($names, array_unique($names));
        $this->get('/api/docs')->assertOk()->assertSee('"/api/openapi.json"', false);
    }

    public function test_the_catalog_answers_as_described(): void
    {
        $id = DB::table('catalog_product_entity')->where('sku', 'MH01')->value('entity_id');
        foreach (['', '/configurations', '/swatches', '/gallery', '/attributes', '/options', '/related', '/upsell', '/crosssell', '/grouped', '/reviews'] as $part) {
            $this->check('GET', "/products/{id}{$part}", "/products/{$id}{$part}".($part === '' ? '?include=all' : ''));
        }
        $this->check('GET', '/products/sku/{sku}', '/products/sku/24-MB01?include=all');
        foreach (['/categories', '/stores', '/currencies', '/countries', '/payments', '/ratings'] as $path) {
            $this->check('GET', $path, $path);
        }
        $this->check('GET', '/categories/{id}', '/categories/14?include=products');
        $this->check('GET', '/categories/{id}/products', '/categories/14/products');
        $this->check('GET', '/categories/{id}/filters', '/categories/14/filters');
        $this->check('GET', '/search', '/search?q=hoodie');
        $this->check('GET', '/page/{path}', '/page/chaz-kangeroo-hoodie.html');
    }

    public function test_the_shopping_answers_as_described(): void
    {
        Tokens::make()->useKey('the-key-of-the-tests');
        $address = ['firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'city' => 'Calder', 'region_id' => 33,
            'postcode' => '49628-7978', 'country_id' => 'US', 'telephone' => '555-1234'];
        DB::table('cataloginventory_stock_item')->where('product_id', DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id'))
            ->update(['qty' => 100, 'is_in_stock' => 1]);
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'payment/checkmo/active'], ['value' => 1]);
        $visitor = ['email' => 'laragento-docs@example.com', 'password' => 'Strong-pass-1', 'first_name' => 'Anna', 'last_name' => 'Bond'];

        $cart = $this->check('POST', '/carts', '/carts')['id'];
        $this->check('POST', '/carts/{cart}/items', "/carts/{$cart}/items", ['sku' => '24-MB01', 'qty' => 2]);
        $this->check('PUT', '/carts/{cart}/items/{sku}', "/carts/{$cart}/items/24-MB01", ['qty' => 1]);
        $this->check('GET', '/carts/{cart}', "/carts/{$cart}");
        $this->check('GET', '/carts/{cart}/totals', "/carts/{$cart}/totals?country_id=US&region_id=33");

        $this->withToken($this->check('POST', '/customer', '/customer', $visitor + ['cart' => $cart])['token']);
        $this->check('GET', '/customer', '/customer');
        $this->check('PUT', '/customer', '/customer', ['first_name' => 'Hanna']);
        $this->check('POST', '/customer/addresses', '/customer/addresses', $address);
        $id = $this->check('GET', '/customer/addresses', '/customer/addresses')[0]['id'];
        $this->check('PUT', '/customer/addresses/{id}', "/customer/addresses/{$id}", $address);
        $this->check('POST', '/customer/compare', '/customer/compare', ['sku' => '24-MB01']);
        $this->check('GET', '/customer/compare', '/customer/compare');
        $this->check('GET', '/compare', '/compare?skus=24-MB01,MH01');
        $this->check('DELETE', '/customer/compare/{sku}', '/customer/compare/24-MB01');
        $this->check('DELETE', '/customer/compare', '/customer/compare');
        $this->check('POST', '/customer/wishlist', '/customer/wishlist', ['sku' => '24-MB01']);
        $item = $this->check('GET', '/customer/wishlist', '/customer/wishlist')[0]['item'];
        $code = $this->check('POST', '/customer/wishlist/share', '/customer/wishlist/share')['code'];
        $this->check('GET', '/wishlists/{code}', "/wishlists/{$code}");
        $this->check('DELETE', '/customer/wishlist/share', '/customer/wishlist/share');
        $this->check('DELETE', '/customer/wishlist/{item}', "/customer/wishlist/{$item}");
        $number = $this->check('POST', '/carts/{cart}/order', '/carts/mine/order',
            ['address' => $address, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])['number'];
        $this->check('GET', '/carts/{cart}/payment', '/carts/mine/payment');
        $this->check('DELETE', '/carts/{cart}/payment', '/carts/mine/payment');
        $this->check('GET', '/customer/orders', '/customer/orders');
        $this->check('GET', '/customer/orders/{number}', "/customer/orders/{$number}");
        $this->check('POST', '/customer/orders/{number}/reorder', "/customer/orders/{$number}/reorder");
        $this->check('DELETE', '/carts/{cart}/items/{sku}', '/carts/mine/items/24-MB01');
        $this->check('DELETE', '/customer/addresses/{id}', "/customer/addresses/{$id}");
        $this->check('POST', '/customer/token', '/customer/token', $visitor);
    }

    private function check(string $method, string $path, string $url, array $body = []): mixed
    {
        $responses = $this->docs['paths']["/api{$path}"][strtolower($method)]['responses'];
        $answer = $this->json($method, "/api{$url}", $body);
        $status = $answer->getStatusCode();
        $this->assertSame((string) array_key_first($responses), (string) $status, "{$method} {$url}: ".substr($answer->getContent(), 0, 300));
        $schema = $responses[$status]['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            $this->assertSame('', $answer->getContent());

            return null;
        }
        $this->compare($schema, $answer->json(), "{$method} {$url}");

        return $answer->json();
    }

    private function compare(array $schema, mixed $value, string $place): void
    {
        if (isset($schema['$ref'])) {
            $schema = $this->docs['components']['schemas'][basename($schema['$ref'])];
        }
        if (! isset($schema['type'])) {
            return;
        }
        if ($value === null) {
            $this->assertTrue($schema['nullable'] ?? false, "{$place} can be null");

            return;
        }
        $isRight = match ($schema['type']) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            // an empty map of PHP is []
            'object' => is_array($value),
        };
        $this->assertTrue($isRight, "{$place} must be {$schema['type']}, it is ".json_encode($value));
        if ($schema['type'] === 'array') {
            foreach ($value as $number => $one) {
                $this->compare($schema['items'], $one, "{$place}.{$number}");
            }
        } elseif (isset($schema['properties'])) {
            $this->assertSame([], array_diff(array_keys($value), array_keys($schema['properties'])), "{$place} has fields without a description");
            foreach ($schema['properties'] as $name => $property) {
                array_key_exists($name, $value) ? $this->compare($property, $value[$name], "{$place}.{$name}") : $this->assertContains(
                    $name, ['gallery', 'configurations', 'swatches', 'attributes', 'options', 'related', 'upsell', 'crosssell', 'grouped', 'products', 'content', 'fields', 'payment_url'], "{$place} has no {$name}"
                );
            }
        }
    }
}
