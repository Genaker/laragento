<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laragento\JsonApi\JsonApi;
use Laragento\Modules\Categories;
use Laragento\Modules\Products;
use Laragento\Modules\Tokens;
use Tests\TestCase;

/** The answers with "Accept: application/vnd.api+json" follow https://jsonapi.org/format/ */
class JsonApiTest extends TestCase
{
    public function test_a_refusal_of_a_module_is_422_without_a_handler_of_the_project(): void
    {
        \Illuminate\Support\Facades\Route::middleware(\Laragento\JsonApi\JsonApi::class)->get('/api/refused', fn () => throw new \Laragento\Modules\ModuleException('Not so'));
        \Illuminate\Support\Facades\Route::get('/refused', fn () => throw new \Laragento\Modules\ModuleException('Not so'));
        $this->getJson('/api/refused')->assertStatus(422)->assertExactJson(['message' => 'Not so']);
        // outside of the API the project decides
        $this->getJson('/refused')->assertStatus(500);
    }

    use DatabaseTransactions;

    public function test_an_old_laravel_says_that_it_cannot(): void
    {
        $answer = $this->ask('/stores');
        class_exists(JsonApiResource::class) ? $answer->assertOk() : $answer->assertStatus(406)->assertJsonPath('errors.0.status', '406');
    }

    public function test_a_product(): void
    {
        $this->needsLaravel();
        $product = Products::make()->full('MH01');
        $answer = $this->document('/products/sku/MH01?include=all');
        $data = $answer['data'];
        $this->assertSame(['products', (string) $product['id'], 'configurable'], [$data['type'], $data['id'], $data['attributes']['product_type']]);
        $this->assertEquals(array_diff_key($product, array_flip(['id', 'type', 'related', 'upsell', 'crosssell'])), array_diff_key($data['attributes'], ['product_type' => 1]));
        $this->assertSame(array_map('strval', array_column($product['related'], 'id')), array_column($data['relationships']['related']['data'], 'id'));

        $answer = $this->document('/products/sku/MH01?include=related&fields[products]=name,product_type');
        $this->assertSame(['name' => $product['name'], 'product_type' => 'configurable'], $this->sorted($answer['data']['attributes']));
        foreach ($answer['included'] as $related) {
            $this->assertSame(['name', 'product_type'], array_keys($this->sorted($related['attributes'])));
        }
        $this->assertArrayNotHasKey('included', $this->document('/products/sku/24-MB01'));
    }

    public function test_a_list_with_its_pages(): void
    {
        $this->needsLaravel();
        $whole = Categories::make()->products(14, ['color' => [49]], '-price', 1, 200);
        $ids = [];
        $url = '/categories/14/products?filter[color]=49&sort=-price&page[size]=4&fields[products]=name,price';
        for ($pages = 0; $url !== null && $pages < 20; $pages++) {
            $answer = $this->document($url);
            $this->assertSame(['name', 'price'], array_keys($this->sorted($answer['data'][0]['attributes'])));
            $this->assertSame([$whole['total'], $pages === 0], [$answer['meta']['total'], $answer['links']['prev'] === null]);
            array_push($ids, ...array_column($answer['data'], 'id'));
            $url = $answer['links']['next'] === null ? null : substr($answer['links']['next'], strpos($answer['links']['next'], '/api') + 4);
        }
        $this->assertSame((int) ceil($whole['total'] / 4), $pages);
        $this->assertSame(array_map('strval', array_column($whole['items'], 'id')), $ids);
        $this->assertSame([], $this->document('/search?q=nothinglikethis')['data']);
    }

    public function test_categories_and_everything_else_for_reading(): void
    {
        $this->needsLaravel();
        $category = $this->document('/categories/14?include=products&page[size]=3');
        $this->assertSame(['parents', 'children', 'products'], array_keys($category['data']['relationships']));
        $this->assertCount(3, $category['data']['relationships']['products']['data']);
        $this->assertSame($category['data'], $this->document('/page/men/tops-men/jackets-men.html?include=products&page[size]=3')['data']);
        $menu = $this->document('/categories');
        $this->assertContains('Jackets', array_column(array_column($menu['included'], 'attributes'), 'name'));
        $id = Products::make()->get('MH01')['id'];
        $this->assertSame(Products::make()->swatches('MH01'), $this->document("/products/{$id}/swatches")['meta']['swatches'], 'the IDs of the options stay');
        foreach (['/stores', '/currencies', '/countries', '/payments', '/ratings', '/categories/14/filters', "/products/{$id}/gallery", "/products/{$id}/related",
            "/products/{$id}/reviews", '/page/chaz-kangeroo-hoodie.html'] as $path) {
            $this->document($path);
        }
    }

    public function test_shopping(): void
    {
        $this->needsLaravel();
        Tokens::make()->useKey('the-key-of-the-tests');
        DB::table('cataloginventory_stock_item')->where('product_id', Products::make()->get('24-MB01')['id'])->update(['qty' => 100, 'is_in_stock' => 1]);
        $cart = $this->document('/carts', 'POST', [], 201)['data'];
        $this->assertSame('carts', $cart['type']);
        $cart = $this->document("/carts/{$cart['id']}/items", 'POST', ['type' => 'cart-items', 'attributes' => ['sku' => '24-MB01', 'qty' => 2]])['data'];
        $this->assertEquals([2, '24-MB01'], [$cart['attributes']['qty'], $cart['attributes']['items'][0]['sku']]);
        $this->document("/carts/{$cart['id']}/totals");
        $login = $this->document('/customer', 'POST', ['type' => 'customers', 'attributes' => ['email' => 'laragento-standard@example.com',
            'password' => 'Strong-pass-1', 'first_name' => 'Anna', 'last_name' => 'Bond', 'cart' => $cart['id']]], 201);
        $this->withToken($login['meta']['token']);
        $this->assertSame($login['data'], $this->document('/customer')['data']);
        $compared = $this->document('/customer/compare', 'POST', ['type' => 'products', 'attributes' => ['sku' => '24-MB01']], 201);
        $this->assertSame('products', $compared['data'][0]['type']);
        $this->assertContains('sku', array_column($compared['meta']['attributes'], 'code'));
        $list = $this->document('/customer/wishlist', 'POST', ['type' => 'wishlist-items', 'attributes' => ['sku' => '24-MB01']], 201);
        $this->assertSame('products', $list['data'][0]['relationships']['product']['data']['type']);
        $this->ask("/customer/wishlist/{$list['data'][0]['id']}", 'DELETE')->assertNoContent();
        $address = ['firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'city' => 'Calder', 'region_id' => 33,
            'postcode' => '49628-7978', 'country_id' => 'US', 'telephone' => '555-1234'];
        $this->document('/customer/addresses', 'POST', ['type' => 'addresses', 'attributes' => $address], 201);
        $order = $this->document('/carts/mine/order', 'POST', ['type' => 'orders', 'attributes' => ['address' => $address, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo']], 201)['data'];
        $this->assertSame($order['id'], $this->document('/customer/orders')['data'][0]['id']);
        $this->assertSame($order['id'], $this->document("/customer/orders/{$order['id']}")['data']['id']);
    }

    public function test_errors(): void
    {
        $this->needsLaravel();
        foreach (['/products/sku/nothing' => 404, '/categories/14/products?sort=nothing' => 400, '/categories/14/products?include=related' => 400,
            '/products/sku/MH01?include=nothing' => 400, '/products/sku/MH01?fields[products]=nothing' => 400, '/customer' => 401] as $url => $status) {
            $answer = $this->ask($url)->assertStatus($status)->assertHeader('Content-Type', JsonApi::TYPE);
            $this->assertSame((string) $status, $answer->json('errors.0.status'), $url);
            $this->assertArrayNotHasKey('data', $answer->json());
        }
        $this->ask('/customer', 'POST', ['type' => 'customers', 'attributes' => ['email' => 'wrong']])->assertStatus(422)->assertJsonPath('errors.0.title', 'Unprocessable Content');
        $this->getJson('/api/stores', ['Accept' => JsonApi::TYPE.';version=1'])->assertStatus(406);
        $this->getJson('/api/stores', ['Accept' => JsonApi::TYPE.';version=1, '.JsonApi::TYPE])->assertOk();
        $this->postJson('/api/carts', [], ['Content-Type' => JsonApi::TYPE.'; charset=utf-8'])->assertStatus(415);
    }

    public function test_others_get_the_short_json(): void
    {
        foreach (['application/json', '*/*', 'text/html,application/xhtml+xml'] as $type) {
            $this->get('/api/products/sku/MH01', ['Accept' => $type])->assertOk()->assertHeader('Content-Type', 'application/json')
                ->assertHeader('Vary', 'Accept')->assertJsonPath('sku', 'MH01');
        }
    }

    private function needsLaravel(): void
    {
        if (! class_exists(JsonApiResource::class)) {
            $this->markTestSkipped('This Laravel has no JSON:API');
        }
    }

    private function ask(string $url, string $method = 'GET', array $data = []): TestResponse
    {
        return $this->json($method, "/api{$url}", $data ? ['data' => $data] : [], ['Accept' => JsonApi::TYPE] + ($data ? ['Content-Type' => JsonApi::TYPE] : []));
    }

    /** Asks and checks the form of the whole document */
    private function document(string $url, string $method = 'GET', array $data = [], int $status = 200): array
    {
        $answer = $this->ask($url, $method, $data);
        $this->assertSame($status, $answer->getStatusCode(), "{$url}: ".substr($answer->getContent(), 0, 300));
        $answer->assertHeader('Content-Type', JsonApi::TYPE)->assertHeader('Vary', 'Accept');
        $document = $answer->json();
        $this->assertSame([], array_diff(array_keys($document), ['data', 'meta', 'links', 'included', 'jsonapi']));
        $this->assertTrue(isset($document['data']) || isset($document['meta']), $url);
        $primary = isset($document['data']['type']) ? [$document['data']] : $document['data'] ?? [];
        $names = [];
        $linked = [];
        foreach ([...$primary, ...$document['included'] ?? []] as $one) {
            $this->assertSame([], array_diff(array_keys($one), ['type', 'id', 'attributes', 'relationships', 'links', 'meta']), $url);
            $this->assertTrue(is_string($one['type']) && is_string($one['id']) && $one['id'] !== '', $url);
            $this->assertSame([], array_intersect(['type', 'id'], array_keys($one['attributes'] ?? [])), $url);
            $this->assertSame([], array_intersect_key($one['attributes'] ?? [], $one['relationships'] ?? []), $url);
            $names[] = "{$one['type']}:{$one['id']}";
            foreach ($one['relationships'] ?? [] as $related) {
                foreach (isset($related['data']['type']) ? [$related['data']] : $related['data'] ?? [] as $link) {
                    $this->assertSame(['id', 'type'], array_keys($this->sorted($link)));
                    $linked[] = "{$link['type']}:{$link['id']}";
                }
            }
        }
        $this->assertSame($names, array_values(array_unique($names)), "{$url}: everything is there once");
        $this->assertSame([], array_diff($linked, $names), "{$url}: everything that is linked is there");
        $this->assertSame([], array_diff(array_slice($names, count($primary)), $linked), "{$url}: nothing is there without a link");

        return $document;
    }

    private function sorted(array $data): array
    {
        ksort($data);

        return $data;
    }
}
