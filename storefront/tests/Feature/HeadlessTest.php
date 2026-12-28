<?php

namespace Tests\Feature;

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
}
