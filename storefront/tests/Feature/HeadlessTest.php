<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Laragento\JsonApi\JsonApi;
use Tests\TestCase;

/** The API for a frontend that is made apart, for example with React or Vue */
class HeadlessTest extends TestCase
{
    public function test_a_page_of_another_website_can_use_the_api()
    {
        $id = $this->id('MH01');
        foreach (["/api/products/{$id}?with=all", '/api/products/sku/MH01', '/api/categories/14?with=products', '/api/categories/14/filters?color=49'] as $url) {
            $this->getJson($url, ['Origin' => 'https://frontend.example.com'])->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
        }
        // the browser asks first when the request has a token or a store view
        $this->call('OPTIONS', '/api/customer', server: $this->transformHeadersToServerVars([
            'Origin' => 'https://frontend.example.com', 'Access-Control-Request-Method' => 'GET', 'Access-Control-Request-Headers' => 'authorization,store',
        ]))->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*')->assertHeader('Access-Control-Allow-Headers', 'authorization,store');
    }

    public function test_a_product_is_bought_through_the_api_alone()
    {
        $cart = $this->postJson('/api/carts')->assertCreated()->json('id');
        $this->postJson("/api/carts/{$cart}/items", ['sku' => 'MH01', 'qty' => 1, 'options' => ['size' => 'M', 'color' => 'Black']])->assertOk();
        $this->getJson("/api/carts/{$cart}")->assertOk()->assertJsonPath('qty', 1)->assertJsonPath('items.0.sku', 'MH01-M-Black');
    }

    public function test_the_limit_of_requests_is_a_setting()
    {
        $limit = function (int $limit): array {
            config(['store.api_limit' => $limit]);
            Route::prefix("limit-{$limit}")->group(base_path('routes/api.php'));

            return collect(Route::getRoutes())->first(fn ($route) => $route->uri() === "limit-{$limit}/currencies")->gatherMiddleware();
        };
        $this->assertContains('throttle:5,1,api', $limit(5));
        $this->assertSame([JsonApi::class], array_values(array_unique($limit(0))));
    }

    public function test_mistakes_are_json_for_every_client(): void
    {
        $any = ['Accept' => '*/*'];
        foreach (['/api/products/sku/NOPE', '/api/no-such-address'] as $address) {
            $this->get($address, $any)->assertNotFound()->assertHeader('Content-Type', 'application/json')->assertJsonStructure(['message']);
        }
        $cart = $this->post('/api/carts', [], $any)->json('id');
        $this->post("/api/carts/{$cart}/items", ['sku' => '24-MB01', 'qty' => 100000], $any)->assertUnprocessable()->assertJsonStructure(['message']);
        $this->assertStringContainsString('text/html', (string) $this->get('/no-such-page')->assertNotFound()->headers->get('Content-Type'));
    }
}
